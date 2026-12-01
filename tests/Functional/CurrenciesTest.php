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
 * Liste des devises avec recherche (RFL-13) : les scénarios du ticket, puis les refus.
 *
 * Frankfurter est simulé par HttpResponses avec sa réponse réelle (tests/Fixtures/Frankfurter/currencies.json) ;
 * le pool cache.exchange_rates est vidé avant et après chaque test. Base de test dédiée : la table
 * users est vidée de même.
 */
final class CurrenciesTest extends WebTestCase
{
    private const string EMAIL = 'alice@example.com';
    private const string PASSWORD = 'correct-Horse-battery-42';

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
        $this->clearTables();

        parent::tearDown();
    }

    public function testConnectedUserGetsEveryCurrencyWithCodeAndName(): void
    {
        $token = $this->accessToken();
        $this->frankfurterAnswers(new MockResponse(self::fixture()));

        $currencies = $this->getCurrencies($token);

        self::assertResponseStatusCodeSame(200);
        self::assertCount(30, $currencies);
        self::assertSame(['code' => 'AUD', 'name' => 'Australian Dollar'], $currencies[0]);
        self::assertSame(['code' => 'ZAR', 'name' => 'South African Rand'], $currencies[29]);
        self::assertContains(['code' => 'ISK', 'name' => 'Icelandic Króna'], $currencies);
        // Triées par code
        $codes = array_column($currencies, 'code');
        $sorted = $codes;
        sort($sorted);
        self::assertSame($sorted, $codes);
        self::assertCount(1, $this->httpResponses()->requests);
    }

    public function testSearchDolReturnsOnlyCurrenciesWhoseCodeOrNameContainsIt(): void
    {
        $token = $this->accessToken();
        $this->frankfurterAnswers(new MockResponse(self::fixture()));

        $currencies = $this->getCurrencies($token, 'dol');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            [
                ['code' => 'AUD', 'name' => 'Australian Dollar'],
                ['code' => 'CAD', 'name' => 'Canadian Dollar'],
                ['code' => 'HKD', 'name' => 'Hong Kong Dollar'],
                ['code' => 'NZD', 'name' => 'New Zealand Dollar'],
                ['code' => 'SGD', 'name' => 'Singapore Dollar'],
                ['code' => 'USD', 'name' => 'United States Dollar'],
            ],
            $currencies,
        );
    }

    public function testSearchMatchesTheCodeWhateverTheCase(): void
    {
        $token = $this->accessToken();
        $this->frankfurterAnswers(new MockResponse(self::fixture()));

        self::assertSame([['code' => 'USD', 'name' => 'United States Dollar']], $this->getCurrencies($token, 'usd'));

        // Deuxième appel servi par le cache : Frankfurter n'est appelé qu'une fois
        self::assertSame([['code' => 'USD', 'name' => 'United States Dollar']], $this->getCurrencies($token, 'USD'));
        self::assertCount(1, $this->httpResponses()->requests);
    }

    public function testWithoutTokenIsUnauthorized(): void
    {
        $this->client->request('GET', '/api/v1/currencies', server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame(
            ['type' => 'about:blank', 'title' => 'Unauthorized', 'status' => 401, 'detail' => 'An access token is required.'],
            $this->json(),
        );
        self::assertSame([], $this->httpResponses()->requests);
    }

    public function testSearchLongerThan50CharactersIsUnprocessable(): void
    {
        $token = $this->accessToken();

        // 50 caractères multi-octets : accepté (la limite compte des caractères, pas des octets)
        $this->frankfurterAnswers(new MockResponse(self::fixture()));
        self::assertSame([], $this->getCurrencies($token, str_repeat('é', 50)));
        self::assertResponseStatusCodeSame(200);

        $this->getCurrencies($token, str_repeat('a', 51));

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        $problem = $this->json();
        self::assertSame('ConstraintViolation', $problem['@type'] ?? null);
        self::assertSame(422, $problem['status'] ?? null);
        self::assertIsArray($problem['violations'] ?? null);
        self::assertCount(1, $problem['violations']);
        self::assertIsArray($problem['violations'][0]);
        self::assertSame('search', $problem['violations'][0]['propertyPath'] ?? null);
        self::assertSame('This value is too long. It should have 50 characters or less.', $problem['violations'][0]['message'] ?? null);
        // Aucune requête de plus vers Frankfurter
        self::assertCount(1, $this->httpResponses()->requests);
    }

    public function testSearchThatIsNotAStringIsUnprocessable(): void
    {
        $token = $this->accessToken();

        $this->client->request('GET', '/api/v1/currencies?search[]=dol', server: ['HTTP_ACCEPT' => 'application/ld+json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token]);

        self::assertResponseStatusCodeSame(422);
        $violations = $this->json()['violations'] ?? null;
        self::assertIsArray($violations);
        self::assertIsArray($violations[0] ?? null);
        self::assertSame('search', $violations[0]['propertyPath'] ?? null);
        self::assertSame([], $this->httpResponses()->requests);
    }

    public function testFrankfurterDownWithoutCacheIsServiceUnavailable(): void
    {
        $token = $this->accessToken();
        $this->frankfurterAnswers(new MockResponse('', ['http_code' => 503]));

        $this->getCurrencies($token);

        self::assertResponseStatusCodeSame(503);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        $problem = $this->json();
        // Problem Details d'API Platform (hors debug, le détail d'une 5xx est masqué par API Platform)
        self::assertSame(503, $problem['status'] ?? null);
        self::assertSame('/errors/503', $problem['type'] ?? null);
        self::assertCount(1, $this->httpResponses()->requests);
    }

    /**
     * Membres de la collection JSON-LD (format de l'API), réduits à leur code et leur nom.
     *
     * @return list<array{code: mixed, name: mixed}>
     */
    private function getCurrencies(string $token, ?string $search = null): array
    {
        $this->client->request(
            'GET',
            '/api/v1/currencies',
            null !== $search ? ['search' => $search] : [],
            server: ['HTTP_ACCEPT' => 'application/ld+json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token],
        );

        if (200 !== $this->client->getResponse()->getStatusCode()) {
            return [];
        }

        // Aucune ressource /api/v1/currencies/{code} n'est annoncée : elle n'existe pas (pas d'opération Get)
        self::assertStringNotContainsString('/api/v1/currencies/', (string) $this->client->getResponse()->getContent());

        $collection = $this->json();
        self::assertSame('Collection', $collection['@type'] ?? null);
        self::assertSame('/api/v1/currencies', $collection['@id'] ?? null);
        self::assertIsArray($collection['member'] ?? null);
        // Liste complète, sans pagination
        self::assertSame(\count($collection['member']), $collection['totalItems'] ?? null);

        $currencies = [];
        foreach ($collection['member'] as $member) {
            self::assertIsArray($member);
            // Ni @id (qui désignerait une route sans ressource) ni autre champ : le type, le code et le nom
            self::assertArrayNotHasKey('@id', $member);
            self::assertSame(['@type', 'code', 'name'], array_keys($member));
            self::assertSame('Currency', $member['@type']);
            $currencies[] = ['code' => $member['code'], 'name' => $member['name']];
        }

        return $currencies;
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

    private function frankfurterAnswers(MockResponse $response): void
    {
        $this->httpResponses()->respondWith($response);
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

    private static function fixture(): string
    {
        $content = file_get_contents(\dirname(__DIR__) . '/Fixtures/Frankfurter/currencies.json');
        self::assertIsString($content);

        return $content;
    }

    private function clearTables(): void
    {
        // Garde-fou : les DELETE sans WHERE ne doivent jamais viser une autre base que celle des tests
        $connection = self::getContainer()->get(Connection::class);
        $database = (string) $connection->getDatabase();
        if (1 !== preg_match('/_test\d*$/', $database)) {
            self::fail(sprintf('Refus de vider les tables : la base "%s" n\'est pas une base de test.', $database));
        }
        $connection->executeStatement('DELETE FROM refresh_tokens');
        $connection->executeStatement('DELETE FROM users');
    }
}
