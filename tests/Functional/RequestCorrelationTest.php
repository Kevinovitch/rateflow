<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Integration\KernelServices;
use Doctrine\DBAL\Connection;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Journaux et corrélation (RFL-24, docs/adr/0019-journaux-json-et-correlation.md) : identifiant X-Request-Id
 * repris ou généré, présent dans la réponse et dans chaque ligne de journal JSON ; niveau des exceptions
 * 4xx et 5xx ; IP du client derrière un proxy de confiance (TRUSTED_PROXIES de .env.test : 192.0.2.0/24).
 *
 * Les lignes sont celles du gestionnaire « captured » de l'environnement test, formatées par le même
 * formateur JSON que la production.
 */
final class RequestCorrelationTest extends WebTestCase
{
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

    /** Contrainte posée le temps d'un test pour faire échouer l'inscription (PostgreSQL la vérifie à l'insertion). */
    private const string FAILING_CONSTRAINT = 'users_simulated_failure';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
    }

    protected function tearDown(): void
    {
        $this->connection()->executeStatement(sprintf('ALTER TABLE users DROP CONSTRAINT IF EXISTS %s', self::FAILING_CONSTRAINT));
        $this->clearUsers();

        parent::tearDown();
    }

    public function testReceivedRequestIdIsReturnedAndOnEveryJsonLogLine(): void
    {
        $this->client->request('GET', '/health', server: ['HTTP_X_REQUEST_ID' => 'abc']);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('X-Request-Id', 'abc');

        $records = $this->logRecords();
        self::assertNotEmpty($records);
        foreach ($records as $record) {
            self::assertSame('abc', $record->extra['request_id'] ?? null, $record->message);

            $line = $this->jsonLine($record);
            self::assertIsArray($line['extra'] ?? null);
            self::assertSame('abc', $line['extra']['request_id'] ?? null);
        }
    }

    public function testRequestIdIsGeneratedWhenAbsent(): void
    {
        $this->client->request('GET', '/health');

        $requestId = $this->client->getResponse()->headers->get('X-Request-Id');
        self::assertIsString($requestId);
        self::assertMatchesRegularExpression(self::UUID, $requestId);
        $this->assertEveryLogLineCarries($requestId);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidRequestIds(): iterable
    {
        yield 'vide' => [''];
        yield 'espace' => ['abc def'];
        yield 'guillemet' => ['abc"}'];
        yield 'commence par un tiret' => ['-abc'];
        yield 'trop long (129 caractères)' => [str_repeat('a', 129)];
    }

    #[DataProvider('invalidRequestIds')]
    public function testInvalidRequestIdIsReplacedByAGeneratedOne(string $received): void
    {
        $this->client->request('GET', '/health', server: ['HTTP_X_REQUEST_ID' => $received]);

        $requestId = $this->client->getResponse()->headers->get('X-Request-Id');
        self::assertIsString($requestId);
        self::assertMatchesRegularExpression(self::UUID, $requestId);
        $this->assertEveryLogLineCarries($requestId);
    }

    public function testLongestAcceptedRequestIdIsKept(): void
    {
        // 128 caractères : 64 + 1 + 30 + 1 + 30 + 2
        $received = str_repeat('a', 64) . '.' . str_repeat('B', 30) . '_' . str_repeat('9', 30) . '-1';

        $this->client->request('GET', '/health', server: ['HTTP_X_REQUEST_ID' => $received]);

        self::assertResponseHeaderSame('X-Request-Id', $received);
    }

    public function testProblemDetailsResponseCarriesTheRequestId(): void
    {
        $this->client->request('GET', '/api/v1/inexistant', server: ['HTTP_X_REQUEST_ID' => 'abc']);

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertResponseHeaderSame('X-Request-Id', 'abc');
        self::assertSame(Level::Info, $this->uncaughtException()->level);
    }

    public function testUnauthorizedResponseCarriesTheRequestId(): void
    {
        $this->client->request('GET', '/api/v1/me', server: ['HTTP_X_REQUEST_ID' => 'abc']);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('X-Request-Id', 'abc');
    }

    public function testMethodNotAllowedIsLoggedAsInfo(): void
    {
        $this->client->request('DELETE', '/health', server: ['HTTP_X_REQUEST_ID' => 'abc']);

        self::assertResponseStatusCodeSame(405);
        self::assertSame(Level::Info, $this->uncaughtException()->level);
    }

    public function testUnprocessableRequestIsLoggedAsInfo(): void
    {
        $this->register(['email' => 'not-an-email', 'password' => 'correct-Horse-battery-42'], 'abc');

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('X-Request-Id', 'abc');

        $record = $this->uncaughtException();
        self::assertSame(Level::Info, $record->level);
        self::assertSame('abc', $record->extra['request_id'] ?? null);
        self::assertSame('INFO', $this->jsonLine($record)['level_name'] ?? null);
    }

    /**
     * Exception inattendue (ici l'écriture refusée par PostgreSQL) : 500, niveau inchangé. Symfony
     * journalise toute 5xx en critical (exception HTTP 5xx comme exception sans statut :
     * App\Tests\Unit\Infrastructure\Logging\HttpErrorListenerTest).
     */
    public function testServerErrorIsStillLoggedAsAnError(): void
    {
        $this->connection()->executeStatement(sprintf('ALTER TABLE users ADD CONSTRAINT %s CHECK (false) NOT VALID', self::FAILING_CONSTRAINT));

        $this->register(['email' => 'new-user@example.com', 'password' => 'correct-Horse-battery-42'], 'abc');

        self::assertResponseStatusCodeSame(500);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertResponseHeaderSame('X-Request-Id', 'abc');

        $record = $this->uncaughtException();
        self::assertGreaterThanOrEqual(Level::Error->value, $record->level->value);
        self::assertSame(Level::Critical, $record->level);
        self::assertSame('abc', $record->extra['request_id'] ?? null);
    }

    public function testTrustedProxyExposesTheClientAddress(): void
    {
        $this->client->request('GET', '/health', server: [
            'REMOTE_ADDR' => '192.0.2.10',
            // Le client a ajouté une adresse de son choix ; l'ALB y ajoute celle qu'il a vue
            'HTTP_X_FORWARDED_FOR' => '198.51.100.99, 203.0.113.7',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_PORT' => '443',
        ]);

        $request = $this->client->getRequest();
        self::assertSame('203.0.113.7', $request->getClientIp());
        self::assertTrue($request->isSecure());
        self::assertSame(443, $request->getPort());
    }

    public function testForwardedHeadersOfAnUntrustedSenderAreIgnored(): void
    {
        $this->client->request('GET', '/health', server: [
            'REMOTE_ADDR' => '198.51.100.20',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.7',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]);

        $request = $this->client->getRequest();
        self::assertSame('198.51.100.20', $request->getClientIp());
        self::assertFalse($request->isSecure());
    }

    private function assertEveryLogLineCarries(string $requestId): void
    {
        $records = $this->logRecords();
        self::assertNotEmpty($records);
        foreach ($records as $record) {
            self::assertSame($requestId, $record->extra['request_id'] ?? null, $record->message);
        }
    }

    /**
     * @param array<string, string> $payload
     */
    private function register(array $payload, string $requestId): void
    {
        $this->client->request(
            'POST',
            '/api/v1/register',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUEST_ID' => $requestId],
            content: json_encode($payload, \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return list<LogRecord>
     */
    private function logRecords(): array
    {
        return array_values(KernelServices::capturedLogs()->getRecords());
    }

    /**
     * Ligne « Uncaught PHP Exception » de l'écouteur d'erreurs de Symfony (canal request).
     */
    private function uncaughtException(): LogRecord
    {
        $found = array_values(array_filter(
            $this->logRecords(),
            static fn(LogRecord $record): bool => str_starts_with($record->message, 'Uncaught PHP Exception '),
        ));
        self::assertCount(1, $found);

        return $found[0];
    }

    /**
     * @return array<mixed>
     */
    private function jsonLine(LogRecord $record): array
    {
        self::assertIsString($record->formatted);
        self::assertStringEndsWith("\n", $record->formatted);
        self::assertStringNotContainsString("\n", rtrim($record->formatted, "\n"), 'Une ligne de journal par record.');

        $line = json_decode($record->formatted, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($line);

        return $line;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function clearUsers(): void
    {
        // Garde-fou : le DELETE sans WHERE ne doit jamais viser une autre base que celle des tests
        $database = (string) $this->connection()->getDatabase();
        if (1 !== preg_match('/_test\d*$/', $database)) {
            self::fail(sprintf('Refus de vider users : la base "%s" n\'est pas une base de test.', $database));
        }
        $this->connection()->executeStatement('DELETE FROM users');
    }
}
