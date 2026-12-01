<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\UI\Api\AuthenticationProblemDetailsListener;
use App\UI\Api\LogoutListener;
use App\UI\Api\ProblemDetailsExceptionListener;
use Doctrine\DBAL\Connection;
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\JWTEncoderInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Connexion JWT et refresh token (RFL-9), déconnexion (RFL-10) : les scénarios des tickets,
 * puis les cas de refus.
 *
 * Base de test dédiée (RFL-42) : chaque test part de tables users et refresh_tokens vides.
 */
final class AuthenticationTest extends WebTestCase
{
    private const string EMAIL = 'alice@example.com';
    private const string PASSWORD = 'correct-Horse-battery-42';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->clearTables();

        $this->postJson('/api/v1/register', ['email' => self::EMAIL, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(201);
    }

    /**
     * Les tests d'intégration du dépôt (tests/Contract) supposent une table users vide :
     * rien ne doit rester après ces tests.
     */
    protected function tearDown(): void
    {
        $this->clearTables();

        parent::tearDown();
    }

    public function testLoginWithValidCredentialsReturnsAccessAndRefreshTokens(): void
    {
        $tokens = $this->login(strtoupper(self::EMAIL), self::PASSWORD);

        self::assertSame(['refresh_token', 'token'], $this->sortedKeys($tokens));
        self::assertCount(3, explode('.', $tokens['token']));
        $header = $this->jwtPart($tokens['token'], 0);
        self::assertSame('RS256', $header['alg'] ?? null);
        $payload = $this->jwtPart($tokens['token'], 1);
        self::assertSame(self::EMAIL, $payload['username'] ?? null);
        self::assertIsInt($payload['iat'] ?? null);
        self::assertIsInt($payload['exp'] ?? null);
        self::assertSame(900, $payload['exp'] - $payload['iat']);
        self::assertSame(1, $this->connection()->fetchOne('SELECT COUNT(*) FROM refresh_tokens WHERE username = ?', [self::EMAIL]));
    }

    public function testRefreshTokenIsStoredHashed(): void
    {
        $tokens = $this->login(self::EMAIL, self::PASSWORD);

        $stored = $this->storedRefreshTokens();
        self::assertCount(1, $stored);
        self::assertNotSame($tokens['refresh_token'], $stored[0]);
        self::assertStringNotContainsString($tokens['refresh_token'], $stored[0]);
        self::assertSame($this->hashed($tokens['refresh_token']), $stored[0]);
    }

    public function testStoredHashCannotBeUsedAsRefreshToken(): void
    {
        $this->login(self::EMAIL, self::PASSWORD);
        $stored = $this->storedRefreshTokens()[0] ?? '';

        // Une copie de la table ne permet pas de rafraîchir
        $this->postJson('/api/v1/token/refresh', ['refresh_token' => $stored]);

        $this->assertUnauthorizedProblem(AuthenticationProblemDetailsListener::REFRESH_TOKEN_INVALID);
    }

    public function testWrongPasswordAndUnknownEmailGetTheSame401(): void
    {
        $this->postJson('/api/v1/login', ['email' => self::EMAIL, 'password' => 'wrong-Password-42']);
        $wrongPassword = $this->assertUnauthorizedProblem(AuthenticationProblemDetailsListener::INVALID_CREDENTIALS);

        $this->postJson('/api/v1/login', ['email' => 'nobody@example.com', 'password' => 'wrong-Password-42']);
        $unknownEmail = $this->assertUnauthorizedProblem(AuthenticationProblemDetailsListener::INVALID_CREDENTIALS);

        self::assertSame($wrongPassword, $unknownEmail);
        self::assertSame(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM refresh_tokens'));
    }

    public function testValidRefreshTokenReturnsNewAccessTokenAndRotatesRefreshToken(): void
    {
        $tokens = $this->login(self::EMAIL, self::PASSWORD);

        $this->postJson('/api/v1/token/refresh', ['refresh_token' => $tokens['refresh_token']]);

        self::assertResponseStatusCodeSame(200);
        $refreshed = $this->tokens();
        self::assertNotSame($tokens['refresh_token'], $refreshed['refresh_token']);
        $this->getMe($refreshed['token']);
        self::assertResponseStatusCodeSame(200);
        // Rotation : l'ancien refresh token est supprimé, seule l'empreinte du nouveau reste
        self::assertSame([$this->hashed($refreshed['refresh_token'])], $this->storedRefreshTokens());
    }

    public function testReusedRefreshTokenIsRejected(): void
    {
        $tokens = $this->login(self::EMAIL, self::PASSWORD);
        $this->postJson('/api/v1/token/refresh', ['refresh_token' => $tokens['refresh_token']]);
        self::assertResponseStatusCodeSame(200);

        $this->postJson('/api/v1/token/refresh', ['refresh_token' => $tokens['refresh_token']]);

        $this->assertUnauthorizedProblem(AuthenticationProblemDetailsListener::REFRESH_TOKEN_INVALID);
    }

    public function testUnknownOrMissingRefreshTokenIsRejected(): void
    {
        $this->postJson('/api/v1/token/refresh', ['refresh_token' => 'not-a-refresh-token']);
        $this->assertUnauthorizedProblem(AuthenticationProblemDetailsListener::REFRESH_TOKEN_INVALID);

        $this->postJson('/api/v1/token/refresh', []);
        $this->assertUnauthorizedProblem(AuthenticationProblemDetailsListener::REFRESH_TOKEN_INVALID);
    }

    public function testExpiredRefreshTokenIsRejected(): void
    {
        $tokens = $this->login(self::EMAIL, self::PASSWORD);
        $this->connection()->executeStatement("UPDATE refresh_tokens SET valid = NOW() - INTERVAL '1 minute'");

        $this->postJson('/api/v1/token/refresh', ['refresh_token' => $tokens['refresh_token']]);

        $this->assertUnauthorizedProblem(AuthenticationProblemDetailsListener::REFRESH_TOKEN_INVALID);
    }

    public function testProtectedEndpointWithoutTokenIs401(): void
    {
        $this->client->request('GET', '/api/v1/me', server: ['HTTP_ACCEPT' => 'application/json']);

        $this->assertUnauthorizedProblem(AuthenticationProblemDetailsListener::TOKEN_NOT_FOUND);
        self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer');
    }

    public function testExpiredAccessTokenIs401(): void
    {
        $encoder = self::getContainer()->get(JWTEncoderInterface::class);
        $expired = $encoder->encode(['username' => self::EMAIL, 'iat' => time() - 1000, 'exp' => time() - 100]);

        $this->getMe($expired);

        $this->assertUnauthorizedProblem(AuthenticationProblemDetailsListener::TOKEN_EXPIRED);
    }

    public function testTamperedAccessTokenIs401(): void
    {
        $token = $this->login(self::EMAIL, self::PASSWORD)['token'];
        [$header, , $signature] = explode('.', $token);
        // Charge utile modifiée (autre utilisateur), signature d'origine
        $forged = $header . '.' . $this->base64Url(json_encode(['username' => 'admin@example.com', 'exp' => time() + 900], \JSON_THROW_ON_ERROR)) . '.' . $signature;

        $this->getMe($forged);
        $this->assertUnauthorizedProblem(AuthenticationProblemDetailsListener::TOKEN_INVALID);

        $this->getMe('not.a.jwt');
        $this->assertUnauthorizedProblem(AuthenticationProblemDetailsListener::TOKEN_INVALID);
    }

    public function testMeReturnsAuthenticatedUserWithoutPasswordHash(): void
    {
        $token = $this->login(self::EMAIL, self::PASSWORD)['token'];

        $this->getMe($token);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $body = $this->json();
        self::assertSame(['id', 'email'], array_keys($body));
        self::assertSame(self::EMAIL, $body['email']);
        self::assertSame(
            $this->connection()->fetchOne('SELECT id FROM users WHERE email = ?', [self::EMAIL]),
            $body['id'],
        );
        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('$argon', $content);
        self::assertStringNotContainsString('$2y$', $content);
        self::assertStringNotContainsString('password', $content);
    }

    public function testLogoutInvalidatesRefreshToken(): void
    {
        $tokens = $this->login(self::EMAIL, self::PASSWORD);

        $this->logout($tokens['refresh_token'], $tokens['token']);

        self::assertResponseStatusCodeSame(204);
        self::assertSame('', $this->client->getResponse()->getContent());
        self::assertSame([], $this->storedRefreshTokens());

        $this->postJson('/api/v1/token/refresh', ['refresh_token' => $tokens['refresh_token']]);
        $this->assertUnauthorizedProblem(AuthenticationProblemDetailsListener::REFRESH_TOKEN_INVALID);
    }

    public function testLogoutWithoutAccessTokenIs401AndKeepsRefreshToken(): void
    {
        $tokens = $this->login(self::EMAIL, self::PASSWORD);

        $this->logout($tokens['refresh_token']);

        $this->assertUnauthorizedProblem(AuthenticationProblemDetailsListener::TOKEN_NOT_FOUND);
        self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer');
        self::assertSame([$this->hashed($tokens['refresh_token'])], $this->storedRefreshTokens());
    }

    public function testLogoutWithoutRefreshTokenIs400(): void
    {
        $tokens = $this->login(self::EMAIL, self::PASSWORD);

        $this->logout(null, $tokens['token']);

        self::assertResponseStatusCodeSame(400);
        self::assertResponseHeaderSame('Content-Type', ProblemDetailsExceptionListener::CONTENT_TYPE);
        self::assertSame(
            ['type' => 'about:blank', 'title' => 'Bad Request', 'status' => 400, 'detail' => LogoutListener::REFRESH_TOKEN_MISSING],
            $this->json(),
        );
        self::assertCount(1, $this->storedRefreshTokens());
    }

    public function testLogoutIsIdempotentAndDoesNotRevealUnknownTokens(): void
    {
        $tokens = $this->login(self::EMAIL, self::PASSWORD);
        $this->logout($tokens['refresh_token'], $tokens['token']);
        self::assertResponseStatusCodeSame(204);

        // Le même token, déjà invalidé, puis un token qui n'a jamais existé : même réponse
        $this->logout($tokens['refresh_token'], $tokens['token']);
        self::assertResponseStatusCodeSame(204);
        self::assertSame('', $this->client->getResponse()->getContent());

        $this->logout('not-a-refresh-token', $tokens['token']);
        self::assertResponseStatusCodeSame(204);
        self::assertSame('', $this->client->getResponse()->getContent());
    }

    public function testLogoutKeepsOtherSessionsUsable(): void
    {
        $first = $this->login(self::EMAIL, self::PASSWORD);
        $second = $this->login(self::EMAIL, self::PASSWORD);

        $this->logout($first['refresh_token'], $first['token']);
        self::assertResponseStatusCodeSame(204);

        $this->postJson('/api/v1/token/refresh', ['refresh_token' => $second['refresh_token']]);
        self::assertResponseStatusCodeSame(200);
    }

    public function testLogoutCannotInvalidateAnotherUsersRefreshToken(): void
    {
        $alice = $this->login(self::EMAIL, self::PASSWORD);
        $this->postJson('/api/v1/register', ['email' => 'bob@example.com', 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(201);
        $bob = $this->login('bob@example.com', self::PASSWORD);

        // Même 204 qu'un token inconnu, mais le token d'Alice reste valable
        $this->logout($alice['refresh_token'], $bob['token']);
        self::assertResponseStatusCodeSame(204);

        $this->postJson('/api/v1/token/refresh', ['refresh_token' => $alice['refresh_token']]);
        self::assertResponseStatusCodeSame(200);
    }

    public function testLogoutOnlyAcceptsPost(): void
    {
        $tokens = $this->login(self::EMAIL, self::PASSWORD);

        $this->client->request('GET', '/api/v1/logout', server: [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $tokens['token'],
        ]);

        self::assertResponseStatusCodeSame(405);
        self::assertCount(1, $this->storedRefreshTokens());
    }

    public function testPublicRoutesNeedNoToken(): void
    {
        $this->client->request('GET', '/api/v1/docs.jsonopenapi');
        self::assertResponseStatusCodeSame(200);

        // /health est hors du firewall : 200, ou 503 si une dépendance manque, jamais 401
        $this->client->request('GET', '/health');
        self::assertNotSame(401, $this->client->getResponse()->getStatusCode());
    }

    public function testApiPlatformDocumentationIsPublicButDataIsNot(): void
    {
        // Point d'entrée et contexte JSON-LD, sans token
        $this->client->request('GET', '/api/v1', server: ['HTTP_ACCEPT' => 'application/ld+json']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('Entrypoint', $this->json()['@type'] ?? null);

        $this->client->request('GET', '/api/v1/index.jsonld');
        self::assertResponseStatusCodeSame(200);

        $this->client->request('GET', '/api/v1/contexts/Entrypoint.jsonld');
        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($this->json()['@context'] ?? null);

        // Publiques mais sans ressource ici : 404 de routage applicatif, pas 401
        foreach (['/api/v1/.well-known/genid/abc', '/api/v1/validation_errors/abc'] as $uri) {
            $this->client->request('GET', $uri);
            self::assertNotSame(401, $this->client->getResponse()->getStatusCode(), $uri);
        }

        // Les routes de données restent protégées
        $this->client->request('GET', '/api/v1/me', server: ['HTTP_ACCEPT' => 'application/json']);
        $this->assertUnauthorizedProblem(AuthenticationProblemDetailsListener::TOKEN_NOT_FOUND);
    }

    /**
     * @return array{token: string, refresh_token: string}
     */
    private function login(string $email, string $password): array
    {
        $this->postJson('/api/v1/login', ['email' => $email, 'password' => $password]);
        self::assertResponseStatusCodeSame(200);

        return $this->tokens();
    }

    /**
     * @return array{token: string, refresh_token: string}
     */
    private function tokens(): array
    {
        $body = $this->json();
        self::assertIsString($body['token'] ?? null);
        self::assertIsString($body['refresh_token'] ?? null);

        return ['token' => $body['token'], 'refresh_token' => $body['refresh_token']];
    }

    /**
     * @return string le corps de la réponse, pour comparer deux refus
     */
    private function assertUnauthorizedProblem(string $detail): string
    {
        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', ProblemDetailsExceptionListener::CONTENT_TYPE);
        self::assertSame(
            ['type' => 'about:blank', 'title' => 'Unauthorized', 'status' => 401, 'detail' => $detail],
            $this->json(),
        );

        return (string) $this->client->getResponse()->getContent();
    }

    /**
     * @param array<string, string> $payload
     */
    private function postJson(string $uri, array $payload): void
    {
        $this->client->request(
            'POST',
            $uri,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: json_encode((object) $payload, \JSON_THROW_ON_ERROR),
        );
    }

    private function logout(?string $refreshToken, ?string $accessToken = null): void
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        if (null !== $accessToken) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $accessToken;
        }

        $this->client->request(
            'POST',
            '/api/v1/logout',
            server: $server,
            content: json_encode(null !== $refreshToken ? ['refresh_token' => $refreshToken] : new \stdClass(), \JSON_THROW_ON_ERROR),
        );
    }

    private function getMe(string $token): void
    {
        $this->client->request('GET', '/api/v1/me', server: [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
        ]);
    }

    /**
     * @param array<string, mixed> $array
     *
     * @return list<string>
     */
    private function sortedKeys(array $array): array
    {
        $keys = array_keys($array);
        sort($keys);

        return $keys;
    }

    /**
     * @return array<string, mixed>
     */
    private function jwtPart(string $token, int $index): array
    {
        $part = explode('.', $token)[$index] ?? '';
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) base64_decode(strtr($part, '-_', '+/'), true), true, flags: \JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /**
     * Format de stockage de Gesdinet (HashedRefreshTokenManager, option hash_tokens).
     */
    private function hashed(string $refreshToken): string
    {
        return 'sha256$' . hash('sha256', $refreshToken);
    }

    /**
     * @return list<string>
     */
    private function storedRefreshTokens(): array
    {
        /** @var list<string> $tokens */
        $tokens = $this->connection()->fetchFirstColumn('SELECT refresh_token FROM refresh_tokens');

        return $tokens;
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        return $decoded;
    }

    private function clearTables(): void
    {
        // Garde-fou : les DELETE sans WHERE ne doivent jamais viser une autre base que celle des tests
        $database = (string) $this->connection()->getDatabase();
        if (1 !== preg_match('/_test\d*$/', $database)) {
            self::fail(sprintf('Refus de vider les tables : la base "%s" n\'est pas une base de test.', $database));
        }
        $this->connection()->executeStatement('DELETE FROM refresh_tokens');
        $this->connection()->executeStatement('DELETE FROM users');
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
