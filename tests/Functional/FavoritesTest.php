<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\UI\Api\ProblemDetailsExceptionListener;
use App\UI\Http\AddFavoritePairController;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Paires favorites (RFL-30) : les deux critères du ticket, puis 401, 422 et l'isolation entre utilisateurs.
 *
 * Les tables users, refresh_tokens et favorite_pairs sont vidées avant et après chaque test (base de
 * test dédiée).
 */
final class FavoritesTest extends WebTestCase
{
    private const string ALICE = 'alice@example.com';
    private const string BOB = 'bob@example.com';
    private const string PASSWORD = 'correct-Horse-battery-42';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->clearTables();
    }

    protected function tearDown(): void
    {
        $this->clearTables();

        parent::tearDown();
    }

    /**
     * Critère : j'ajoute EUR→USD à mes favoris → elle apparaît dans GET /api/v1/favorites.
     */
    public function testAddedPairAppearsInTheFavorites(): void
    {
        $token = $this->accessToken(self::ALICE);

        $this->addFavorite($token, ['source' => 'EUR', 'target' => 'USD']);

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertFalse($this->client->getResponse()->headers->has('Location'));
        self::assertSame(['source' => 'EUR', 'target' => 'USD'], $this->json());

        $this->listFavorites($token);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSame([['source' => 'EUR', 'target' => 'USD']], $this->json());
    }

    /**
     * Critère : EUR→USD déjà en favori, je l'ajoute de nouveau → 409.
     */
    public function testAddingAPairAlreadyInTheFavoritesIsAConflict(): void
    {
        $token = $this->accessToken(self::ALICE);
        $this->addFavorite($token, ['source' => 'EUR', 'target' => 'USD']);
        self::assertResponseStatusCodeSame(201);

        $this->addFavorite($token, ['source' => 'EUR', 'target' => 'USD']);

        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', ProblemDetailsExceptionListener::CONTENT_TYPE);
        self::assertSame(
            [
                'type' => 'about:blank',
                'title' => 'Conflict',
                'status' => 409,
                'detail' => 'The pair EUR → USD is already in your favorites.',
            ],
            $this->json(),
        );

        $this->listFavorites($token);
        self::assertSame([['source' => 'EUR', 'target' => 'USD']], $this->json());
    }

    public function testListIsEmptyWithoutFavoritesAndSortedBySourceThenTarget(): void
    {
        $token = $this->accessToken(self::ALICE);

        $this->listFavorites($token);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $this->json());

        // La paire inverse est une autre paire
        foreach ([['USD', 'EUR'], ['EUR', 'USD'], ['EUR', 'JPY']] as [$source, $target]) {
            $this->addFavorite($token, ['source' => $source, 'target' => $target]);
            self::assertResponseStatusCodeSame(201);
        }

        $this->listFavorites($token);
        self::assertSame(
            [['source' => 'EUR', 'target' => 'JPY'], ['source' => 'EUR', 'target' => 'USD'], ['source' => 'USD', 'target' => 'EUR']],
            $this->json(),
        );
    }

    public function testEachUserSeesOnlyTheirOwnFavoritesAndMayAddTheSamePair(): void
    {
        $alice = $this->accessToken(self::ALICE);
        $bob = $this->accessToken(self::BOB);
        $this->addFavorite($alice, ['source' => 'EUR', 'target' => 'USD']);
        $this->addFavorite($alice, ['source' => 'GBP', 'target' => 'CHF']);

        $this->listFavorites($bob);
        self::assertSame([], $this->json());

        // La paire d'Alice n'empêche pas Bob de l'ajouter
        $this->addFavorite($bob, ['source' => 'EUR', 'target' => 'USD']);
        self::assertResponseStatusCodeSame(201);

        $this->listFavorites($bob);
        self::assertSame([['source' => 'EUR', 'target' => 'USD']], $this->json());
        $this->listFavorites($alice);
        self::assertSame([['source' => 'EUR', 'target' => 'USD'], ['source' => 'GBP', 'target' => 'CHF']], $this->json());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>|null}>
     */
    public static function unauthenticatedRequests(): iterable
    {
        yield 'GET' => ['GET', null];
        yield 'POST' => ['POST', ['source' => 'EUR', 'target' => 'USD']];
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    #[DataProvider('unauthenticatedRequests')]
    public function testRequiresAnAccessToken(string $method, ?array $payload): void
    {
        $this->client->request(
            $method,
            '/api/v1/favorites',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: null !== $payload ? json_encode($payload, \JSON_THROW_ON_ERROR) : null,
        );

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', ProblemDetailsExceptionListener::CONTENT_TYPE);
        self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer');
        self::assertSame(401, $this->json()['status'] ?? null);
    }

    public function testRejectsAnInvalidAccessToken(): void
    {
        $this->listFavorites('not-a-jwt');

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', ProblemDetailsExceptionListener::CONTENT_TYPE);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<array{propertyPath: string, message: string, code: string|null}>}>
     */
    public static function invalidPayloads(): iterable
    {
        $notIso = '"%s" is not a current ISO 4217 currency code (three uppercase letters, e.g. "EUR").';
        $code = AddFavoritePairController::INVALID_FAVORITE_PAIR_ERROR;
        $notBlank = 'c1051bb4-d103-4f74-8988-acbcafc7fdc3';

        yield 'même devise' => [
            ['source' => 'EUR', 'target' => 'EUR'],
            [['propertyPath' => 'target', 'message' => 'This value should be different from "source" (EUR).', 'code' => $code]],
        ];
        yield 'codes inconnus ou en minuscules' => [
            ['source' => 'eur', 'target' => 'ABC'],
            [
                ['propertyPath' => 'source', 'message' => sprintf($notIso, 'eur'), 'code' => $code],
                ['propertyPath' => 'target', 'message' => sprintf($notIso, 'ABC'), 'code' => $code],
            ],
        ];
        yield 'champs absents' => [
            [],
            [
                ['propertyPath' => 'source', 'message' => 'This value should not be blank.', 'code' => $notBlank],
                ['propertyPath' => 'target', 'message' => 'This value should not be blank.', 'code' => $notBlank],
            ],
        ];
        yield 'code non textuel' => [
            ['source' => 978, 'target' => 'USD'],
            [['propertyPath' => 'source', 'message' => 'This value should be of type string.', 'code' => null]],
        ];
    }

    /**
     * @param array<string, mixed>                                                  $payload
     * @param list<array{propertyPath: string, message: string, code: string|null}> $violations
     */
    #[DataProvider('invalidPayloads')]
    public function testRejectsInvalidDataWithOneViolationPerField(array $payload, array $violations): void
    {
        $token = $this->accessToken(self::ALICE);

        $this->addFavorite($token, $payload);

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', ProblemDetailsExceptionListener::CONTENT_TYPE);
        $problem = $this->json();
        self::assertSame('Unprocessable Content', $problem['title'] ?? null);
        self::assertSame(422, $problem['status'] ?? null);
        self::assertSame($violations, $problem['violations'] ?? null);

        $this->listFavorites($token);
        self::assertSame([], $this->json());
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function addFavorite(string $token, array $payload): void
    {
        $this->client->request(
            'POST',
            '/api/v1/favorites',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            ],
            content: json_encode((object) $payload, \JSON_THROW_ON_ERROR),
        );
    }

    private function listFavorites(string $token): void
    {
        $this->client->request(
            'GET',
            '/api/v1/favorites',
            server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token],
        );
    }

    private function accessToken(string $email): string
    {
        foreach (['/api/v1/register' => 201, '/api/v1/login' => 200] as $uri => $status) {
            $this->client->request(
                'POST',
                $uri,
                server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
                content: json_encode(['email' => $email, 'password' => self::PASSWORD], \JSON_THROW_ON_ERROR),
            );
            self::assertResponseStatusCodeSame($status);
        }

        $token = $this->json()['token'] ?? null;
        self::assertIsString($token);

        return $token;
    }

    /**
     * @return array<mixed>
     */
    private function json(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function clearTables(): void
    {
        // Garde-fou : les DELETE sans WHERE ne doivent jamais viser une autre base que celle des tests
        $connection = $this->connection();
        $database = (string) $connection->getDatabase();
        if (1 !== preg_match('/_test\d*$/', $database)) {
            self::fail(sprintf('Refus de vider les tables : la base "%s" n\'est pas une base de test.', $database));
        }
        $connection->executeStatement('DELETE FROM favorite_pairs');
        $connection->executeStatement('DELETE FROM refresh_tokens');
        $connection->executeStatement('DELETE FROM users');
    }
}
