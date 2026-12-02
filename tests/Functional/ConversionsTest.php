<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Double\HttpResponses;
use App\Tests\Integration\KernelServices;
use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Conversion d'un montant (RFL-14) : les scénarios du ticket, puis les refus ; enregistrement dans
 * l'historique (RFL-15).
 *
 * Frankfurter est simulé par HttpResponses : la liste des devises par sa réponse réelle
 * (tests/Fixtures/Frankfurter/currencies.json), le taux EUR → USD à 1.0850. Le pool
 * cache.exchange_rates et les tables users, refresh_tokens et conversions sont vidés avant et
 * après chaque test.
 */
final class ConversionsTest extends WebTestCase
{
    private const string EMAIL = 'alice@example.com';
    private const string PASSWORD = 'correct-Horse-battery-42';
    private const string RATE_EUR_USD = '{"date":"2026-12-01","base":"EUR","quote":"USD","rate":1.0850}';

    /** Contrainte posée le temps d'un test pour faire échouer l'écriture de l'historique (PostgreSQL la vérifie à l'insertion). */
    private const string FAILING_CONSTRAINT = 'conversions_simulated_failure';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // Un seul kernel pour tout le test : la doublure HTTP et le pool restent ceux du test
        $this->client->disableReboot();
        $this->clearTables();
        $this->cache()->clear();
    }

    protected function tearDown(): void
    {
        $this->cache()->clear();
        $this->connection()->executeStatement(sprintf('ALTER TABLE conversions DROP CONSTRAINT IF EXISTS %s', self::FAILING_CONSTRAINT));
        $this->clearTables();

        parent::tearDown();
    }

    public function testConverts100EurToUsdAtRate10850(): void
    {
        $token = $this->accessToken();
        $this->frankfurterAnswers(new MockResponse(self::currencies()), new MockResponse(self::RATE_EUR_USD));

        $this->convert($token, ['amount' => '100', 'source' => 'EUR', 'target' => 'USD']);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(
            ['amount' => '108.50', 'currency' => 'USD', 'rate' => '1.085', 'rateDate' => '2026-12-01', 'source' => 'EUR', 'target' => 'USD'],
            $this->json(),
        );
        // Rien d'enregistré : aucune ressource à désigner
        self::assertResponseNotHasHeader('Location');
        self::assertResponseNotHasHeader('Content-Location');
        self::assertStringNotContainsString('@id', (string) $this->client->getResponse()->getContent());

        $urls = array_column($this->httpResponses()->requests, 'url');
        self::assertCount(2, $urls);
        self::assertStringContainsString('/currencies', $urls[0]);
        self::assertStringContainsString('/rate/EUR/USD', $urls[1]);
    }

    public function testSuccessfulConversionIsRecordedInTheHistory(): void
    {
        $token = $this->accessToken();
        $this->frankfurterAnswers(new MockResponse(self::currencies()), new MockResponse(self::RATE_EUR_USD));

        $this->convert($token, ['amount' => '100', 'source' => 'EUR', 'target' => 'USD']);

        self::assertResponseStatusCodeSame(200);
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT c.source_amount::text, c.source_currency, c.converted_amount::text, c.converted_currency, c.rate::text, c.rate_date::text
               FROM conversions c JOIN users u ON u.id = c.user_id
              WHERE u.email = ?',
            [self::EMAIL],
        );
        self::assertSame([[
            'source_amount' => '100.0000',
            'source_currency' => 'EUR',
            'converted_amount' => '108.5000',
            'converted_currency' => 'USD',
            'rate' => '1.085000000000',
            'rate_date' => '2026-12-01',
        ]], $rows);
        self::assertSame(1, $this->conversionCount());
    }

    public function testRefusedConversionRecordsNothing(): void
    {
        $token = $this->accessToken();
        $this->frankfurterAnswers(new MockResponse(self::currencies()), new MockResponse(self::fixture('not-found.json'), ['http_code' => 404]));

        $this->convert($token, ['amount' => '-5', 'source' => 'EUR', 'target' => 'USD']);
        self::assertResponseStatusCodeSame(422);
        $this->convert($token, ['amount' => '100', 'source' => 'EUR', 'target' => 'USD']);
        self::assertResponseStatusCodeSame(422);

        self::assertSame(0, $this->conversionCount());
    }

    public function testFailingHistoryStillAnswersTheConversionAndLogsTheFailure(): void
    {
        $token = $this->accessToken();
        $this->frankfurterAnswers(new MockResponse(self::currencies()), new MockResponse(self::RATE_EUR_USD));
        // Toute ligne est refusée par PostgreSQL : l'échec traverse le vrai dépôt Doctrine
        $this->connection()->executeStatement(sprintf('ALTER TABLE conversions ADD CONSTRAINT %s CHECK (false) NOT VALID', self::FAILING_CONSTRAINT));

        $log = $this->capturingErrorLog(function () use ($token): void {
            $this->convert($token, ['amount' => '100', 'source' => 'EUR', 'target' => 'USD']);
        });

        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            ['amount' => '108.50', 'currency' => 'USD', 'rate' => '1.085', 'rateDate' => '2026-12-01', 'source' => 'EUR', 'target' => 'USD'],
            $this->json(),
        );
        self::assertSame(0, $this->conversionCount());
        self::assertStringContainsString('[error] Conversion not recorded in the history: Doctrine\\DBAL\\Exception\\DriverException.', $log);
        self::assertStringNotContainsString('108.5', $log);
    }

    public function testSameCurrencyConvertsAtRateOneWithoutAskingForARate(): void
    {
        $token = $this->accessToken();
        $this->frankfurterAnswers(new MockResponse(self::currencies()));

        $before = gmdate('Y-m-d');
        $this->convert($token, ['amount' => '100', 'source' => 'EUR', 'target' => 'EUR']);
        $after = gmdate('Y-m-d');

        self::assertResponseStatusCodeSame(200);
        $result = $this->json();
        self::assertSame(['amount' => '100.00', 'currency' => 'EUR', 'rate' => '1', 'source' => 'EUR', 'target' => 'EUR'], array_diff_key($result, ['rateDate' => true]));
        // Taux identité, daté du jour de la conversion (UTC)
        self::assertContains($result['rateDate'] ?? null, [$before, $after]);
        // La liste des devises seulement, aucun taux demandé
        self::assertCount(1, $this->httpResponses()->requests);
    }

    public function testNegativeAmountIsUnprocessableOnAmount(): void
    {
        $token = $this->accessToken();
        $this->frankfurterAnswers(new MockResponse(self::currencies()));

        $this->convert($token, ['amount' => '-5', 'source' => 'EUR', 'target' => 'USD']);

        $this->assertViolations(['amount' => 'This value should be strictly positive.']);
        self::assertCount(1, $this->httpResponses()->requests);
    }

    public function testUnknownTargetCurrencyIsUnprocessableOnTarget(): void
    {
        $token = $this->accessToken();
        $this->frankfurterAnswers(new MockResponse(self::currencies()));

        $this->convert($token, ['amount' => '100', 'source' => 'EUR', 'target' => 'XYZ']);

        $this->assertViolations(['target' => '"XYZ" is not a current ISO 4217 currency code (three uppercase letters, e.g. "EUR").']);
    }

    public function testCurrencyThatTheEcbNoLongerPublishesIsUnprocessableOnTarget(): void
    {
        $token = $this->accessToken();
        $this->frankfurterAnswers(new MockResponse(self::currencies()));

        $this->convert($token, ['amount' => '100', 'source' => 'EUR', 'target' => 'RUB']);

        $this->assertViolations(['target' => 'The currency "RUB" is not available for conversion.']);
    }

    public function testAmountSentAsAJsonNumberIsUnprocessableOnAmount(): void
    {
        $token = $this->accessToken();

        $this->client->request(
            'POST',
            '/api/v1/conversions',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token],
            content: '{"amount": 100, "source": "EUR", "target": "USD"}',
        );

        $this->assertViolations(['amount' => 'This value should be of type string.'], checkCodes: false);
        // Refusé avant la commande : ni liste des devises ni taux
        self::assertSame([], $this->httpResponses()->requests);
    }

    public function testMoreDecimalsThanTheSourceCurrencyIsUnprocessableOnAmount(): void
    {
        $token = $this->accessToken();
        $this->frankfurterAnswers(new MockResponse(self::currencies()));

        $this->convert($token, ['amount' => '100.123', 'source' => 'EUR', 'target' => 'USD']);

        $this->assertViolations(['amount' => 'Amount "100.123" has more than 2 decimal(s), the precision of EUR.']);
    }

    public function testMissingFieldsAreUnprocessable(): void
    {
        $token = $this->accessToken();

        $this->convert($token, []);

        $this->assertViolations([
            'amount' => 'This value should not be blank.',
            'source' => 'This value should not be blank.',
            'target' => 'This value should not be blank.',
        ], checkCodes: false);
        self::assertSame([], $this->httpResponses()->requests);
    }

    public function testWithoutTokenIsUnauthorized(): void
    {
        $this->client->request(
            'POST',
            '/api/v1/conversions',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: '{"amount": "100", "source": "EUR", "target": "USD"}',
        );

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame(
            ['type' => 'about:blank', 'title' => 'Unauthorized', 'status' => 401, 'detail' => 'An access token is required.'],
            $this->json(),
        );
        self::assertSame([], $this->httpResponses()->requests);
    }

    public function testFrankfurterDownWithoutCachedRateIsServiceUnavailable(): void
    {
        $token = $this->accessToken();
        $this->frankfurterAnswers(new MockResponse(self::currencies()), new MockResponse('', ['http_code' => 503]));

        $this->convert($token, ['amount' => '100', 'source' => 'EUR', 'target' => 'USD']);

        self::assertResponseStatusCodeSame(503);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        $problem = $this->json();
        self::assertSame(['type', 'title', 'status', 'detail'], array_keys($problem));
        self::assertSame('Service Unavailable', $problem['title']);
        self::assertSame(503, $problem['status']);
        // Le détail d'une 5xx n'est exposé qu'en mode debug, celui des tests (ProblemDetailsExceptionListener)
        self::assertSame('No exchange rate is available from EUR to USD.', $problem['detail']);
        self::assertCount(2, $this->httpResponses()->requests);
    }

    public function testPairThatTheSourceDoesNotQuoteIsUnprocessable(): void
    {
        $token = $this->accessToken();
        $this->frankfurterAnswers(new MockResponse(self::currencies()), new MockResponse(self::fixture('not-found.json'), ['http_code' => 404]));

        $this->convert($token, ['amount' => '100', 'source' => 'EUR', 'target' => 'USD']);

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame(
            [
                'type' => 'about:blank',
                'title' => 'Unprocessable Content',
                'status' => 422,
                'detail' => 'No exchange rate is available from EUR to USD. The rate source does not support this currency pair.',
            ],
            $this->json(),
        );
    }

    /**
     * @param array<string, string> $expected champ => message, dans l'ordre
     */
    private function assertViolations(array $expected, bool $checkCodes = true): void
    {
        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');

        $problem = $this->json();
        self::assertSame('Unprocessable Content', $problem['title'] ?? null);
        self::assertSame(422, $problem['status'] ?? null);
        self::assertIsArray($problem['violations'] ?? null);

        $violations = [];
        foreach ($problem['violations'] as $violation) {
            self::assertIsArray($violation);
            self::assertIsString($violation['propertyPath'] ?? null);
            $violations[$violation['propertyPath']] = $violation['message'] ?? null;
            if ($checkCodes) {
                self::assertSame('b4f1c2d3-8e7a-4c6b-9d5e-2a1f0e9d8c7b', $violation['code'] ?? null);
            }
        }
        self::assertSame($expected, $violations);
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
            content: json_encode((object) $payload, \JSON_THROW_ON_ERROR),
        );
    }

    private function accessToken(): string
    {
        $this->postJson('/api/v1/register', ['email' => self::EMAIL, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(201);
        $this->postJson('/api/v1/login', ['email' => self::EMAIL, 'password' => self::PASSWORD]);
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

    private function frankfurterAnswers(MockResponse ...$responses): void
    {
        $this->httpResponses()->respondWith(...$responses);
    }

    /**
     * Services du conteneur de test, celui du client (même kernel, KernelTestCase::$kernel).
     */
    private function httpResponses(): HttpResponses
    {
        return KernelServices::get(HttpResponses::class);
    }

    private function cache(): CacheItemPoolInterface
    {
        return KernelServices::cachePool('cache.exchange_rates');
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

    private static function currencies(): string
    {
        return self::fixture('currencies.json');
    }

    private static function fixture(string $name): string
    {
        $content = file_get_contents(\dirname(__DIR__) . '/Fixtures/Frankfurter/' . $name);
        self::assertIsString($content);

        return $content;
    }

    private function conversionCount(): int
    {
        $count = $this->connection()->fetchOne('SELECT count(*) FROM conversions');
        self::assertIsInt($count);

        return $count;
    }

    /**
     * Exécute $action en redirigeant error_log(), sortie du logger par défaut de Symfony, vers un
     * fichier temporaire, et renvoie ce qui y a été écrit.
     */
    private function capturingErrorLog(callable $action): string
    {
        $file = tempnam(sys_get_temp_dir(), 'rateflow-log-');
        self::assertIsString($file);
        $previous = ini_set('error_log', $file);

        try {
            $action();
        } finally {
            ini_set('error_log', false === $previous ? '' : $previous);
        }

        $log = file_get_contents($file);
        unlink($file);
        self::assertIsString($log);

        return $log;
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
        $connection->executeStatement('DELETE FROM conversions');
        $connection->executeStatement('DELETE FROM refresh_tokens');
        $connection->executeStatement('DELETE FROM users');
    }
}
