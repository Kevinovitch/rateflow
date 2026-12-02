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
use Symfony\Component\Uid\Uuid;

/**
 * Consultation de l'historique (RFL-16) : les scénarios du ticket, puis les refus et la coexistence
 * avec la conversion (POST /api/v1/conversions, RFL-14).
 *
 * Les conversions sont insérées directement dans la table conversions, à des instants choisis ; les
 * tables users, refresh_tokens et conversions sont vidées avant et après chaque test (base de test dédiée).
 */
final class ConversionHistoryTest extends WebTestCase
{
    private const string ALICE = 'alice@example.com';
    private const string BOB = 'bob@example.com';
    private const string PASSWORD = 'correct-Horse-battery-42';
    private const string INVALID_PARAMETER_CODE = '6d3c9a8e-2f41-4b7a-a5c0-91e8d4b2f7c3';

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

    /**
     * Scénario : 25 conversions ; page=2&itemsPerPage=10 → 10 conversions, de la plus récente à la plus ancienne.
     */
    public function testSecondPageOfTenAmongTwentyFiveIsMostRecentFirst(): void
    {
        $token = $this->accessToken(self::ALICE);
        // Conversion n° i à 2026-11-20 10:i UTC, de i × 100 EUR : la n° 25 est la plus récente
        for ($i = 1; $i <= 25; ++$i) {
            $this->insertConversion(self::ALICE, sprintf('%d', $i * 100), 'EUR', sprintf('%d.%d', intdiv($i * 1085, 10), $i * 1085 % 10), 'USD', '1.085', sprintf('2026-11-20 10:%02d:00+00', $i));
        }

        $collection = $this->getHistory($token, ['page' => '2', 'itemsPerPage' => '10']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(25, $collection['totalItems']);
        $members = self::members($collection);
        self::assertCount(10, $members);
        // Page 2 : n° 15 à 6
        self::assertSame(
            ['1500.00', '1400.00', '1300.00', '1200.00', '1100.00', '1000.00', '900.00', '800.00', '700.00', '600.00'],
            array_column($members, 'sourceAmount'),
        );
        self::assertSame('2026-11-20T10:15:00+00:00', $members[0]['performedAt']);
        self::assertSame('2026-11-20T10:06:00+00:00', $members[9]['performedAt']);
        self::assertSame(
            [
                '@id' => '/api/v1/conversions?itemsPerPage=10&page=2',
                '@type' => 'PartialCollectionView',
                'first' => '/api/v1/conversions?itemsPerPage=10&page=1',
                'last' => '/api/v1/conversions?itemsPerPage=10&page=3',
                'previous' => '/api/v1/conversions?itemsPerPage=10&page=1',
                'next' => '/api/v1/conversions?itemsPerPage=10&page=3',
            ],
            $collection['view'] ?? null,
        );
    }

    public function testMembersHaveNoIdAndExposeAmountsAndRateAsExactStrings(): void
    {
        $token = $this->accessToken(self::ALICE);
        $id = $this->insertConversion(self::ALICE, '1000000', 'IDR', '16234', 'JPY', '0.016234000001', '2026-11-20 10:00:00+00', '2026-11-19');

        $collection = $this->getHistory($token);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('/api/v1/conversions', $collection['@id'] ?? null);
        self::assertSame('Collection', $collection['@type'] ?? null);
        // Une seule page, aucun filtre : pas de vue
        self::assertArrayNotHasKey('view', $collection);
        // Gabarit de recherche Hydra : les quatre filtres
        self::assertIsArray($collection['search'] ?? null);
        self::assertSame('/api/v1/conversions{?source,target,from,to}', $collection['search']['template'] ?? null);
        self::assertSame(
            [[
                '@type' => 'Conversion',
                'id' => $id,
                'sourceAmount' => '1000000.00',
                'source' => 'IDR',
                'convertedAmount' => '16234',
                'target' => 'JPY',
                'rate' => '0.016234000001',
                'rateDate' => '2026-11-19',
                'performedAt' => '2026-11-20T10:00:00+00:00',
            ]],
            $collection['member'] ?? null,
        );
        // Aucune ressource /api/v1/conversions/{id} n'est annoncée : elle n'existe pas (pas d'opération Get)
        self::assertStringNotContainsString('/api/v1/conversions/', (string) $this->client->getResponse()->getContent());
    }

    /**
     * Scénario : filtre source=EUR du 01/11 au 15/11, jours de Paris inclus.
     */
    public function testFilterOnSourceAndDaysOfParisKeepsOnlyMatchingConversions(): void
    {
        $token = $this->accessToken(self::ALICE);
        // Novembre : Paris est à UTC+1
        $this->insertConversion(self::ALICE, '1', 'EUR', '1.08', 'USD', '1.085', '2026-10-31 22:59:59+00'); // 31/10 23:59:59 Paris : exclue
        $this->insertConversion(self::ALICE, '2', 'EUR', '2.17', 'USD', '1.085', '2026-10-31 23:00:00+00'); // 01/11 00:00 Paris : incluse
        $this->insertConversion(self::ALICE, '3', 'EUR', '3.26', 'USD', '1.085', '2026-11-10 12:00:00+00'); // incluse
        $this->insertConversion(self::ALICE, '4', 'USD', '3.69', 'EUR', '0.921658986175', '2026-11-10 13:00:00+00'); // autre source : exclue
        $this->insertConversion(self::ALICE, '5', 'EUR', '5.42', 'USD', '1.085', '2026-11-15 22:30:00+00'); // 15/11 23:30 Paris : incluse
        $this->insertConversion(self::ALICE, '6', 'EUR', '6.51', 'USD', '1.085', '2026-11-15 23:00:00+00'); // 16/11 00:00 Paris : exclue
        $this->insertConversion(self::ALICE, '7', 'EUR', '7.60', 'USD', '1.085', '2026-11-15 23:30:00+00'); // 16/11 00:30 Paris : exclue

        $collection = $this->getHistory($token, ['source' => 'EUR', 'from' => '2026-11-01', 'to' => '2026-11-15']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(3, $collection['totalItems']);
        $members = self::members($collection);
        self::assertSame(['5.00', '3.00', '2.00'], array_column($members, 'sourceAmount'));
        self::assertSame(['EUR', 'EUR', 'EUR'], array_column($members, 'source'));
        self::assertSame(
            ['2026-11-15T22:30:00+00:00', '2026-11-10T12:00:00+00:00', '2026-10-31T23:00:00+00:00'],
            array_column($members, 'performedAt'),
        );
        // Filtres appliqués, une seule page : la vue les reprend, sans first ni last
        self::assertSame(
            ['@id' => '/api/v1/conversions?from=2026-11-01&source=EUR&to=2026-11-15', '@type' => 'PartialCollectionView'],
            $collection['view'] ?? null,
        );
    }

    public function testFilterOnTargetKeepsOnlyThatTargetCurrency(): void
    {
        $token = $this->accessToken(self::ALICE);
        $this->insertConversion(self::ALICE, '100', 'EUR', '108.50', 'USD', '1.085', '2026-11-20 10:00:00+00');
        $this->insertConversion(self::ALICE, '100', 'EUR', '16234', 'JPY', '162.34', '2026-11-20 11:00:00+00');

        $members = self::members($this->getHistory($token, ['target' => 'JPY']));

        self::assertSame(['JPY'], array_column($members, 'target'));
    }

    /**
     * Scénario : un autre utilisateur a des conversions → je n'en vois aucune.
     */
    public function testConversionsOfAnotherUserAreNeverVisible(): void
    {
        $this->accessToken(self::BOB);
        for ($i = 1; $i <= 3; ++$i) {
            $this->insertConversion(self::BOB, '100', 'EUR', '108.50', 'USD', '1.085', sprintf('2026-11-20 10:0%d:00+00', $i));
        }
        $aliceToken = $this->accessToken(self::ALICE);

        $collection = $this->getHistory($aliceToken);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(0, $collection['totalItems']);
        self::assertSame([], $collection['member'] ?? null);

        // Une conversion d'Alice : seule elle, et le total ne compte pas celles de Bob
        $this->insertConversion(self::ALICE, '50', 'EUR', '54.25', 'USD', '1.085', '2026-11-20 09:00:00+00');
        $collection = $this->getHistory($aliceToken, ['source' => 'EUR']);

        self::assertSame(1, $collection['totalItems']);
        self::assertSame(['50.00'], array_column(self::members($collection), 'sourceAmount'));
    }

    public function testDefaultPageSizeIsThirtyAndMaximumIsOneHundred(): void
    {
        $token = $this->accessToken(self::ALICE);
        for ($i = 1; $i <= 31; ++$i) {
            $this->insertConversion(self::ALICE, '100', 'EUR', '108.50', 'USD', '1.085', sprintf('2026-11-20 10:%02d:00+00', $i));
        }

        $collection = $this->getHistory($token);
        self::assertCount(30, self::members($collection));
        self::assertSame(31, $collection['totalItems']);
        self::assertIsArray($collection['view'] ?? null);
        self::assertSame('/api/v1/conversions?page=2', $collection['view']['next'] ?? null);

        $collection = $this->getHistory($token, ['itemsPerPage' => '100']);
        self::assertResponseStatusCodeSame(200);
        self::assertCount(31, self::members($collection));

        // Au-delà de la dernière page : vide, sans erreur
        $collection = $this->getHistory($token, ['page' => '3']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $collection['member'] ?? null);
        self::assertSame(31, $collection['totalItems']);
    }

    public function testCurrencyAbsentFromTheCatalogGivesAnEmptyList(): void
    {
        $token = $this->accessToken(self::ALICE);
        $this->insertConversion(self::ALICE, '100', 'EUR', '108.50', 'USD', '1.085', '2026-11-20 10:00:00+00');

        $collection = $this->getHistory($token, ['source' => 'XYZ']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(0, $collection['totalItems']);
        self::assertSame([], $collection['member'] ?? null);
        // Rien n'est demandé au catalogue des devises
        self::assertSame([], $this->httpResponses()->requests);
    }

    /**
     * @param array<string, string|list<string>> $parameters
     * @param array<string, string>              $expected   paramètre => message
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidParameters')]
    public function testInvalidParametersAreUnprocessableWithOneViolationPerParameter(array $parameters, array $expected): void
    {
        $token = $this->accessToken(self::ALICE);

        $this->getHistory($token, $parameters);

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        $problem = $this->json();
        self::assertSame('ConstraintViolation', $problem['@type'] ?? null);
        self::assertSame(422, $problem['status'] ?? null);
        self::assertIsArray($problem['violations'] ?? null);

        $violations = [];
        foreach ($problem['violations'] as $violation) {
            self::assertIsArray($violation);
            self::assertIsString($violation['propertyPath'] ?? null);
            self::assertSame(self::INVALID_PARAMETER_CODE, $violation['code'] ?? null);
            $violations[$violation['propertyPath']] = $violation['message'] ?? null;
        }
        self::assertSame($expected, $violations);
    }

    /**
     * @return iterable<string, array{array<string, string|list<string>>, array<string, string>}>
     */
    public static function invalidParameters(): iterable
    {
        $page = 'This value should be a positive integer.';
        $itemsPerPage = 'This value should be an integer between 1 and 100.';
        $date = 'This value should be a valid date in the YYYY-MM-DD format.';

        yield 'page 0' => [['page' => '0'], ['page' => $page]];
        yield 'page négative' => [['page' => '-1'], ['page' => $page]];
        yield 'page non entière' => [['page' => 'deux'], ['page' => $page]];
        yield 'page en tableau' => [['page' => ['2']], ['page' => $page]];
        yield 'itemsPerPage 0' => [['itemsPerPage' => '0'], ['itemsPerPage' => $itemsPerPage]];
        yield 'itemsPerPage 101' => [['itemsPerPage' => '101'], ['itemsPerPage' => $itemsPerPage]];
        yield 'date inexistante' => [['from' => '2026-02-30'], ['from' => $date]];
        yield 'date au mauvais format' => [['to' => '15/11/2026'], ['to' => $date]];
        yield 'from après to' => [['from' => '2026-11-16', 'to' => '2026-11-15'], ['to' => 'This value should be on or after "from" (2026-11-16).']];
        yield 'tout à la fois' => [
            ['page' => '0', 'itemsPerPage' => '101', 'from' => 'hier', 'to' => '2026-13-01'],
            ['page' => $page, 'itemsPerPage' => $itemsPerPage, 'from' => $date, 'to' => $date],
        ];
    }

    public function testSameDayForFromAndToIsAccepted(): void
    {
        $token = $this->accessToken(self::ALICE);
        $this->insertConversion(self::ALICE, '100', 'EUR', '108.50', 'USD', '1.085', '2026-11-15 12:00:00+00');

        $collection = $this->getHistory($token, ['from' => '2026-11-15', 'to' => '2026-11-15']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(1, $collection['totalItems']);
    }

    public function testWithoutTokenIsUnauthorized(): void
    {
        $this->client->request('GET', '/api/v1/conversions', server: ['HTTP_ACCEPT' => 'application/ld+json']);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame(
            ['type' => 'about:blank', 'title' => 'Unauthorized', 'status' => 401, 'detail' => 'An access token is required.'],
            $this->json(),
        );
    }

    public function testUserIsTakenFromTheTokenNeverFromAParameter(): void
    {
        $this->accessToken(self::BOB);
        $this->insertConversion(self::BOB, '100', 'EUR', '108.50', 'USD', '1.085', '2026-11-20 10:00:00+00');
        $aliceToken = $this->accessToken(self::ALICE);
        $bobId = $this->userId(self::BOB);

        foreach (['user' => $bobId, 'userId' => $bobId, 'email' => self::BOB, 'userEmail' => self::BOB] as $name => $value) {
            $collection = $this->getHistory($aliceToken, [$name => $value]);
            self::assertResponseStatusCodeSame(200);
            self::assertSame(0, $collection['totalItems']);
        }
    }

    public function testConversionStillWorksAndAppearsInTheHistory(): void
    {
        $token = $this->accessToken(self::ALICE);
        $this->httpResponses()->respondWith(
            new MockResponse(self::fixture('currencies.json')),
            new MockResponse('{"date":"2026-12-01","base":"EUR","quote":"USD","rate":1.0850}'),
        );

        $this->client->request(
            'POST',
            '/api/v1/conversions',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token],
            content: '{"amount": "100", "source": "EUR", "target": "USD"}',
        );

        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            ['amount' => '108.50', 'currency' => 'USD', 'rate' => '1.085', 'rateDate' => '2026-12-01', 'source' => 'EUR', 'target' => 'USD'],
            $this->json(),
        );

        $members = self::members($this->getHistory($token));
        self::assertCount(1, $members);
        self::assertSame(
            ['sourceAmount' => '100.00', 'source' => 'EUR', 'convertedAmount' => '108.50', 'target' => 'USD', 'rate' => '1.085', 'rateDate' => '2026-12-01'],
            array_intersect_key($members[0], array_flip(['sourceAmount', 'source', 'convertedAmount', 'target', 'rate', 'rateDate'])),
        );
    }

    public function testOtherMethodsOnTheCollectionAreNotAllowed(): void
    {
        $token = $this->accessToken(self::ALICE);

        $this->client->request('DELETE', '/api/v1/conversions', server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token]);

        self::assertResponseStatusCodeSame(405);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
    }

    public function testOpenApiDocumentsTheListWithItsParameters(): void
    {
        $this->client->request('GET', '/api/v1/docs.jsonopenapi');

        self::assertResponseStatusCodeSame(200);
        $paths = $this->json()['paths'] ?? null;
        self::assertIsArray($paths);
        self::assertIsArray($paths['/api/v1/conversions'] ?? null);
        self::assertArrayNotHasKey('/api/v1/conversions/{id}', $paths);

        $get = $paths['/api/v1/conversions']['get'] ?? null;
        self::assertIsArray($get);
        self::assertIsArray($get['parameters'] ?? null);
        $parameters = array_column($get['parameters'], 'schema', 'name');
        self::assertSame(['page', 'itemsPerPage', 'source', 'target', 'from', 'to'], array_keys($parameters));
        // Bornes réelles, pas celles de la pagination d'API Platform (itemsPerPage à partir de 0)
        self::assertSame(['type' => 'integer', 'minimum' => 1, 'default' => 1], $parameters['page']);
        self::assertSame(['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 30], $parameters['itemsPerPage']);
        // Collection paginée : le schéma de réponse décrit la vue Hydra
        self::assertIsArray($get['responses'] ?? null);
        self::assertStringContainsString(
            '#/components/schemas/HydraCollectionBaseSchema"',
            json_encode($get['responses']['200'] ?? null, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES),
        );
        // La liste des devises est toujours documentée
        self::assertArrayHasKey('/api/v1/currencies', $paths);
    }

    /**
     * Collection JSON-LD (format de l'API) ; vérifie au passage que ses membres n'ont pas d'@id.
     *
     * @param array<string, string|list<string>> $parameters
     *
     * @return array<mixed>
     */
    private function getHistory(string $token, array $parameters = []): array
    {
        $this->client->request(
            'GET',
            '/api/v1/conversions',
            $parameters,
            server: ['HTTP_ACCEPT' => 'application/ld+json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token],
        );

        $collection = $this->json();
        if (200 !== $this->client->getResponse()->getStatusCode()) {
            return $collection;
        }

        self::assertSame('Collection', $collection['@type'] ?? null);
        self::assertIsArray($collection['member'] ?? null);
        foreach ($collection['member'] as $member) {
            self::assertIsArray($member);
            self::assertArrayNotHasKey('@id', $member);
            self::assertSame(
                ['@type', 'id', 'sourceAmount', 'source', 'convertedAmount', 'target', 'rate', 'rateDate', 'performedAt'],
                array_keys($member),
            );
        }

        return $collection;
    }

    /**
     * @param array<mixed> $collection
     *
     * @return list<array<string, mixed>>
     */
    private static function members(array $collection): array
    {
        /** @var list<array<string, mixed>> $members vérifié par getHistory() */
        $members = $collection['member'];

        return $members;
    }

    /**
     * @return string identifiant de la conversion insérée
     */
    private function insertConversion(
        string $email,
        string $sourceAmount,
        string $source,
        string $convertedAmount,
        string $target,
        string $rate,
        string $performedAt,
        string $rateDate = '2026-11-19',
    ): string {
        $id = Uuid::v7()->toRfc4122();
        $this->connection()->insert('conversions', [
            'id' => $id,
            'user_id' => $this->userId($email),
            'source_amount' => $sourceAmount,
            'source_currency' => $source,
            'converted_amount' => $convertedAmount,
            'converted_currency' => $target,
            'rate' => $rate,
            'rate_date' => $rateDate,
            'performed_at' => $performedAt,
        ]);

        return $id;
    }

    private function userId(string $email): string
    {
        $id = $this->connection()->fetchOne('SELECT id::text FROM users WHERE email = ?', [$email]);
        self::assertIsString($id);

        return $id;
    }

    private function accessToken(string $email): string
    {
        $this->postJson('/api/v1/register', ['email' => $email, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(201);
        $this->postJson('/api/v1/login', ['email' => $email, 'password' => self::PASSWORD]);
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

    private static function fixture(string $name): string
    {
        $content = file_get_contents(\dirname(__DIR__) . '/Fixtures/Frankfurter/' . $name);
        self::assertIsString($content);

        return $content;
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
