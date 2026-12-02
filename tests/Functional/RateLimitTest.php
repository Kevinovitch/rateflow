<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Double\HttpResponses;
use App\Tests\Integration\KernelServices;
use App\Tests\ProductionRateLimitsKernel;
use App\UI\Api\AuthenticationProblemDetailsListener;
use App\UI\Api\ConversionRateLimitListener;
use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Limitation de débit (RFL-19, docs/adr/0017-limitation-de-debit.md) : les scénarios du ticket,
 * avec les limites de production (ProductionRateLimitsKernel : 60 conversions par minute et par
 * utilisateur, 5 échecs de connexion par minute).
 *
 * Les pools cache.rate_limiter (compteurs, Redis) et cache.exchange_rates, et les tables users,
 * refresh_tokens et conversions sont vidés avant et après chaque test.
 */
final class RateLimitTest extends WebTestCase
{
    private const string ALICE = 'alice@example.com';
    private const string BOB = 'bob@example.com';
    private const string PASSWORD = 'correct-Horse-battery-42';
    private const int CONVERSIONS_PER_MINUTE = 60;
    private const int LOGIN_ATTEMPTS = 5;
    private const string RATE_EUR_USD = '{"date":"2026-12-01","base":"EUR","quote":"USD","rate":1.0850}';
    private const array CONVERSION = ['amount' => '100', 'source' => 'EUR', 'target' => 'USD'];

    private KernelBrowser $client;

    protected static function getKernelClass(): string
    {
        return ProductionRateLimitsKernel::class;
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // Un seul kernel pour tout le test : la doublure HTTP reste celle du test
        $this->client->disableReboot();
        $this->clear();
    }

    protected function tearDown(): void
    {
        $this->clear();

        parent::tearDown();
    }

    public function testThe61stConversionWithinAMinuteIsRefusedWith429AndRetryAfter(): void
    {
        $token = $this->accessToken(self::ALICE);
        $this->frankfurterAnswers();

        for ($request = 1; $request <= self::CONVERSIONS_PER_MINUTE; ++$request) {
            $this->convert($token, self::CONVERSION);
            self::assertResponseStatusCodeSame(200);
            self::assertResponseHeaderSame('RateLimit-Limit', '60');
            self::assertResponseHeaderSame('RateLimit-Remaining', (string) (self::CONVERSIONS_PER_MINUTE - $request));
        }

        // Devise refusée par ConvertCurrencyHandler (422) : seul un refus en amont du handler donne 429
        $this->convert($token, ['amount' => '100', 'source' => 'EUR', 'target' => 'RUB']);

        self::assertResponseStatusCodeSame(429);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame(
            ['type' => 'about:blank', 'title' => 'Too Many Requests', 'status' => 429, 'detail' => ConversionRateLimitListener::DETAIL],
            $this->json(),
        );
        $retryAfter = $this->intHeader('Retry-After');
        self::assertGreaterThanOrEqual(1, $retryAfter);
        // Échéance arrondie à la seconde supérieure par le limiteur : jusqu'à 61 s pour une fenêtre de 60
        self::assertLessThanOrEqual(61, $retryAfter);
        self::assertResponseHeaderSame('RateLimit-Limit', '60');
        self::assertResponseHeaderSame('RateLimit-Remaining', '0');
        self::assertSame($retryAfter, $this->intHeader('RateLimit-Reset'));
    }

    public function testARefusedConversionIsNeitherHandledNorRecorded(): void
    {
        $token = $this->accessToken(self::ALICE);
        $this->frankfurterAnswers();
        $this->exhaustConversions($token);
        self::assertSame(self::CONVERSIONS_PER_MINUTE, $this->conversionCount());
        $calls = \count($this->httpResponses()->requests);

        $this->convert($token, self::CONVERSION);

        self::assertResponseStatusCodeSame(429);
        // Aucune ligne de plus : ni commande traitée ni événement ConversionPerformed
        self::assertSame(self::CONVERSIONS_PER_MINUTE, $this->conversionCount());
        self::assertCount($calls, $this->httpResponses()->requests);
    }

    public function testAnotherUserIsNotBlocked(): void
    {
        $alice = $this->accessToken(self::ALICE);
        $bob = $this->accessToken(self::BOB);
        $this->frankfurterAnswers();
        $this->exhaustConversions($alice);
        $this->convert($alice, self::CONVERSION);
        self::assertResponseStatusCodeSame(429);

        $this->convert($bob, self::CONVERSION);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('RateLimit-Remaining', (string) (self::CONVERSIONS_PER_MINUTE - 1));
        self::assertResponseHeaderSame('RateLimit-Reset', '0');
    }

    public function testThe6thLoginAfter5FailuresWithinAMinuteIsRefusedWith429ProblemDetails(): void
    {
        $this->register(self::ALICE);

        for ($attempt = 1; $attempt <= self::LOGIN_ATTEMPTS; ++$attempt) {
            $this->login(self::ALICE, 'wrong-Password-' . $attempt);
            self::assertResponseStatusCodeSame(401);
        }

        // Même avec le bon mot de passe : la tentative est refusée avant la vérification
        $this->login(self::ALICE, self::PASSWORD);

        self::assertResponseStatusCodeSame(429);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame(
            ['type' => 'about:blank', 'title' => 'Too Many Requests', 'status' => 429, 'detail' => AuthenticationProblemDetailsListener::TOO_MANY_LOGIN_ATTEMPTS],
            $this->json(),
        );
        self::assertSame(60, $this->intHeader('Retry-After'));
        self::assertResponseNotHasHeader('WWW-Authenticate');
        self::assertArrayNotHasKey('token', $this->json());
    }

    public function testLoginThrottlingIsPerEmail(): void
    {
        $this->register(self::ALICE);
        $this->register(self::BOB);
        for ($attempt = 0; $attempt <= self::LOGIN_ATTEMPTS; ++$attempt) {
            $this->login(self::ALICE, 'wrong-Password');
        }
        self::assertResponseStatusCodeSame(429);

        $this->login(self::BOB, self::PASSWORD);

        self::assertResponseStatusCodeSame(200);
    }

    public function testASuccessfulLoginResetsTheFailureCount(): void
    {
        $this->register(self::ALICE);
        for ($attempt = 1; $attempt < self::LOGIN_ATTEMPTS; ++$attempt) {
            $this->login(self::ALICE, 'wrong-Password');
        }
        $this->login(self::ALICE, self::PASSWORD);
        self::assertResponseStatusCodeSame(200);

        for ($attempt = 1; $attempt <= self::LOGIN_ATTEMPTS; ++$attempt) {
            $this->login(self::ALICE, 'wrong-Password');
            self::assertResponseStatusCodeSame(401);
        }
    }

    private function exhaustConversions(string $token): void
    {
        for ($request = 1; $request <= self::CONVERSIONS_PER_MINUTE; ++$request) {
            $this->convert($token, self::CONVERSION);
            self::assertResponseStatusCodeSame(200);
        }
    }

    /**
     * @param array<string, string> $payload
     */
    private function convert(string $token, array $payload): void
    {
        $this->client->request(
            'POST',
            '/api/v1/conversions',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token],
            content: json_encode($payload, \JSON_THROW_ON_ERROR),
        );
    }

    private function register(string $email): void
    {
        $this->postJson('/api/v1/register', ['email' => $email, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(201);
    }

    private function login(string $email, string $password): void
    {
        $this->postJson('/api/v1/login', ['email' => $email, 'password' => $password]);
    }

    private function accessToken(string $email): string
    {
        $this->register($email);
        $this->login($email, self::PASSWORD);
        self::assertResponseStatusCodeSame(200);

        $token = $this->json()['token'] ?? null;
        self::assertIsString($token);

        return $token;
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
            content: json_encode($payload, \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * Liste des devises et taux EUR → USD, servis une fois puis lus dans cache.exchange_rates.
     */
    private function frankfurterAnswers(): void
    {
        $currencies = file_get_contents(\dirname(__DIR__) . '/Fixtures/Frankfurter/currencies.json');
        self::assertIsString($currencies);

        $this->httpResponses()->respondWith(new MockResponse($currencies), new MockResponse(self::RATE_EUR_USD));
    }

    /**
     * Service du conteneur de test, celui du client (même kernel, KernelTestCase::$kernel).
     */
    private function httpResponses(): HttpResponses
    {
        return KernelServices::get(HttpResponses::class);
    }

    private function intHeader(string $name): int
    {
        $value = $this->client->getResponse()->headers->get($name);
        self::assertIsString($value, $name);
        self::assertMatchesRegularExpression('/^\d+$/', $value, $name);

        return (int) $value;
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

    private function conversionCount(): int
    {
        $count = $this->connection()->fetchOne('SELECT count(*) FROM conversions');
        self::assertIsInt($count);

        return $count;
    }

    private function pool(string $id): CacheItemPoolInterface
    {
        $pool = self::getContainer()->get($id);
        self::assertInstanceOf(CacheItemPoolInterface::class, $pool);

        return $pool;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function clear(): void
    {
        $this->pool('cache.rate_limiter')->clear();
        $this->pool('cache.exchange_rates')->clear();

        // Garde-fou : les DELETE sans WHERE ne doivent jamais viser une autre base que celle des tests
        $connection = $this->connection();
        $database = (string) $connection->getDatabase();
        if (1 !== preg_match('/_test\d*$/', $database)) {
            self::fail(sprintf('Refus de vider les tables : la base "%s" n\'est pas une base de test.', $database));
        }
        $connection->executeStatement('DELETE FROM conversions');
        $connection->executeStatement('DELETE FROM refresh_tokens');
        $connection->executeStatement('DELETE FROM users');
    }
}
