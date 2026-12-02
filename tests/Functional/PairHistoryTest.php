<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Domain\Money\Period;
use App\Tests\Double\HttpResponses;
use App\Tests\Integration\KernelServices;
use App\UI\Http\PairHistoryController;
use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Évolution d'une paire (RFL-31) : les critères du ticket, puis 401, 503 et les autres refus.
 *
 * Frankfurter est simulé par HttpResponses. L'horloge n'étant pas figée, la série simulée est
 * construite autour d'aujourd'hui (Francfort) : un taux par jour du lundi au vendredi de la
 * période, précédé du taux d'un jour antérieur, comme le fait Frankfurter quand le premier jour
 * n'a pas de publication. Le pool cache.exchange_rates et les tables users et refresh_tokens sont
 * vidés avant et après chaque test.
 */
final class PairHistoryTest extends WebTestCase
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

    public function testOneMonthGivesOneRatePerBusinessDayOfTheLastMonth(): void
    {
        $token = $this->accessToken();
        [$firstDay, $lastDay] = self::period(Period::OneMonth);
        $series = self::businessDaySeries($firstDay, $lastDay);
        $this->httpResponses()->respondWith(new MockResponse($series['json']));

        $this->history($token, 'EUR', 'USD', '1M');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(['from' => 'EUR', 'to' => 'USD', 'period' => '1M', 'rates' => $series['expected']], $this->json());
        // Un mois compte au moins 20 jours ouvrés, aucun de week-end
        self::assertGreaterThanOrEqual(20, \count($series['expected']));
        foreach ($series['expected'] as $rate) {
            self::assertLessThan(6, (int) (new \DateTimeImmutable($rate['date']))->format('N'));
        }

        $requests = $this->httpResponses()->requests;
        self::assertCount(1, $requests);
        self::assertSame(
            sprintf('https://api.frankfurter.dev/v2/rates?providers=ecb&base=EUR&quotes=USD&from=%s&to=%s', $firstDay->format('Y-m-d'), $lastDay->format('Y-m-d')),
            $requests[0]['url'],
        );
    }

    public function testFiveYearsIsUnprocessable(): void
    {
        $token = $this->accessToken();

        $this->history($token, 'EUR', 'USD', '5Y');

        $this->assertViolations(['period' => '"5Y" is not a supported period (expected one of 1W, 1M, 3M, 1Y).']);
        self::assertSame([], $this->httpResponses()->requests);
    }

    public function testWithoutTokenIsUnauthorized(): void
    {
        $this->client->request('GET', '/api/v1/rates/EUR/USD/history?period=1M', server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame(
            ['type' => 'about:blank', 'title' => 'Unauthorized', 'status' => 401, 'detail' => 'An access token is required.'],
            $this->json(),
        );
        self::assertSame([], $this->httpResponses()->requests);
    }

    public function testFrankfurterDownWithoutCachedSeriesIsServiceUnavailable(): void
    {
        $token = $this->accessToken();
        $this->httpResponses()->respondWith(new MockResponse('', ['http_code' => 503]));

        $this->history($token, 'EUR', 'USD', '1M');

        self::assertResponseStatusCodeSame(503);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame(
            // Le détail d'une 5xx n'est exposé qu'en mode debug, celui des tests (ProblemDetailsExceptionListener)
            ['type' => 'about:blank', 'title' => 'Service Unavailable', 'status' => 503, 'detail' => 'No exchange rate is available from EUR to USD.'],
            $this->json(),
        );
    }

    public function testCachedSeriesIsServedWhileFrankfurterIsDown(): void
    {
        $token = $this->accessToken();
        [$firstDay, $lastDay] = self::period(Period::OneWeek);
        $series = self::businessDaySeries($firstDay, $lastDay);
        $this->httpResponses()->respondWith(new MockResponse($series['json']), new MockResponse('', ['http_code' => 503]));

        $this->history($token, 'EUR', 'USD', '1W');
        $this->history($token, 'EUR', 'USD', '1W');

        self::assertResponseStatusCodeSame(200);
        self::assertSame($series['expected'], $this->json()['rates'] ?? null);
        self::assertCount(1, $this->httpResponses()->requests);
    }

    public function testInvalidCurrenciesAndMissingPeriodAreUnprocessable(): void
    {
        $token = $this->accessToken();

        $this->client->request('GET', '/api/v1/rates/eur/XYZ/history', server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token]);

        $this->assertViolations([
            'from' => '"eur" is not a current ISO 4217 currency code (three uppercase letters, e.g. "EUR").',
            'to' => '"XYZ" is not a current ISO 4217 currency code (three uppercase letters, e.g. "EUR").',
            'period' => '"" is not a supported period (expected one of 1W, 1M, 3M, 1Y).',
        ]);
        self::assertSame([], $this->httpResponses()->requests);
    }

    public function testSameCurrencyTwiceIsUnprocessable(): void
    {
        $token = $this->accessToken();

        $this->history($token, 'EUR', 'EUR', '1M');

        $this->assertViolations(['to' => 'This value should be different from "from" (EUR).']);
    }

    public function testPairThatTheEcbDoesNotQuoteIsUnprocessable(): void
    {
        $token = $this->accessToken();
        // Réponse réelle de /v2/rates?base=EUR&quotes=KWD&providers=ecb
        $this->httpResponses()->respondWith(new MockResponse('[]'));

        $this->history($token, 'EUR', 'KWD', '1M');

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertSame(
            [
                'type' => 'about:blank',
                'title' => 'Unprocessable Content',
                'status' => 422,
                'detail' => 'No exchange rate is available from EUR to KWD. The rate source does not support this currency pair.',
            ],
            $this->json(),
        );
    }

    /**
     * Aujourd'hui à Francfort et le premier jour de la période.
     *
     * @return array{\DateTimeImmutable, \DateTimeImmutable}
     */
    private static function period(Period $period): array
    {
        $lastDay = new \DateTimeImmutable('today', new \DateTimeZone('Europe/Berlin'));

        return [$period->firstDay($lastDay), $lastDay];
    }

    /**
     * Réponse de Frankfurter : le taux du jour qui précède la période, puis un taux par jour du lundi
     * au vendredi de la période ; et les taux attendus dans la réponse de l'API.
     *
     * @return array{json: string, expected: list<array{date: string, rate: string}>}
     */
    private static function businessDaySeries(\DateTimeImmutable $firstDay, \DateTimeImmutable $lastDay): array
    {
        $entries = [];
        $expected = [];
        $day = $firstDay->modify('-1 day');
        for ($i = 0; $day <= $lastDay; $day = $day->modify('+1 day'), ++$i) {
            if ((int) $day->format('N') >= 6) {
                continue;
            }
            // Toujours terminé par 1 : un zéro final serait retiré (« 1.0810 » vaut « 1.081 », ADR 0010)
            $rate = sprintf('1.08%02d1', $i);
            $entries[] = sprintf('{"date":"%s","base":"EUR","quote":"USD","rate":%s}', $day->format('Y-m-d'), $rate);
            if ($day >= $firstDay) {
                $expected[] = ['date' => $day->format('Y-m-d'), 'rate' => $rate];
            }
        }

        return ['json' => '[' . implode(',', $entries) . ']', 'expected' => $expected];
    }

    private function history(string $token, string $from, string $to, string $period): void
    {
        $this->client->request(
            'GET',
            sprintf('/api/v1/rates/%s/%s/history?period=%s', $from, $to, $period),
            server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token],
        );
    }

    /**
     * @param array<string, string> $expected paramètre => message, dans l'ordre
     */
    private function assertViolations(array $expected): void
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
            self::assertSame(PairHistoryController::INVALID_PARAMETER_ERROR, $violation['code'] ?? null);
            $violations[$violation['propertyPath']] = $violation['message'] ?? null;
        }
        self::assertSame($expected, $violations);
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
