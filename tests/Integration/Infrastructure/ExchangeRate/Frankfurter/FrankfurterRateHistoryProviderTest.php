<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\ExchangeRate\Frankfurter;

use App\Domain\Money\Currency;
use App\Domain\Money\Exception\ExchangeRateUnavailable;
use App\Domain\Money\Exception\UnsupportedCurrency;
use App\Domain\Money\ExchangeRate;
use App\Infrastructure\ExchangeRate\Frankfurter\FrankfurterRateHistoryProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Adaptateur de la série temporelle face à un MockHttpClient : aucun appel réseau.
 * tests/Fixtures/Frankfurter/rates-eur-usd.json est la réponse réelle de
 * GET /v2/rates?base=EUR&quotes=USD&from=2026-11-01&to=2026-12-01&providers=ecb : le 1er novembre
 * étant un dimanche, Frankfurter y ajoute en tête le taux du vendredi 30 octobre.
 */
final class FrankfurterRateHistoryProviderTest extends TestCase
{
    private const string BASE_URI = 'https://api.frankfurter.dev/v2/';

    /** @var list<array{method: string, url: string}> */
    private array $requests = [];

    public function testRequestsTheEcbTimeSeriesOfThePair(): void
    {
        $provider = $this->providerAnswering(new MockResponse(self::fixture('rates-eur-usd.json')));

        $provider->ratesBetween(Currency::of('EUR'), Currency::of('USD'), self::day('2026-11-01'), self::day('2026-12-01'));

        self::assertCount(1, $this->requests);
        self::assertSame('GET', $this->requests[0]['method']);
        self::assertSame('https://api.frankfurter.dev/v2/rates', strtok($this->requests[0]['url'], '?'));
        parse_str((string) parse_url($this->requests[0]['url'], \PHP_URL_QUERY), $query);
        self::assertEquals(['providers' => 'ecb', 'base' => 'EUR', 'quotes' => 'USD', 'from' => '2026-11-01', 'to' => '2026-12-01'], $query);
    }

    public function testReturnsOneRatePerEcbPublicationDayWithinThePeriod(): void
    {
        $provider = $this->providerAnswering(new MockResponse(self::fixture('rates-eur-usd.json')));

        $rates = $provider->ratesBetween(Currency::of('EUR'), Currency::of('USD'), self::day('2026-11-01'), self::day('2026-12-01'));

        $days = array_map(static fn(ExchangeRate $rate): string => $rate->date()->format('Y-m-d'), $rates);
        // 22 jours ouvrés du 2 novembre au 1er décembre ; le 30 octobre, hors période, est écarté
        self::assertCount(22, $rates);
        self::assertSame('2026-11-02', $days[0]);
        self::assertSame('2026-12-01', $days[21]);
        self::assertNotContains('2026-10-30', $days);
        foreach ($rates as $rate) {
            self::assertSame('EUR', $rate->base()->code());
            self::assertSame('USD', $rate->quote()->code());
            // Aucun samedi (6) ni dimanche (7)
            self::assertLessThan(6, (int) $rate->date()->format('N'));
        }
        self::assertSame('1.1216', $rates[0]->rate());
        self::assertSame('1.099', $rates[14]->rate());
        self::assertEquals(new \DateTimeImmutable('2026-12-01', new \DateTimeZone('UTC')), $rates[21]->date());
    }

    public function testKeepsEachRateExactlyAsWritten(): void
    {
        // Réponse réelle de /v2/rates?base=IDR&quotes=EUR&from=2026-11-30&to=2026-12-02&providers=ecb
        $provider = $this->providerAnswering(new MockResponse('[{"date":"2026-11-30","base":"IDR","quote":"EUR","rate":0.000049903},{"date":"2026-12-01","base":"IDR","quote":"EUR","rate":0.000049935},{"date":"2026-12-02","base":"IDR","quote":"EUR","rate":0.00005003}]'));

        $rates = $provider->ratesBetween(Currency::of('IDR'), Currency::of('EUR'), self::day('2026-11-30'), self::day('2026-12-02'));

        self::assertSame(['0.000049903', '0.000049935', '0.00005003'], array_map(static fn(ExchangeRate $rate): string => $rate->rate(), $rates));
    }

    public function testSortsByDateWhateverTheOrderOfTheResponse(): void
    {
        $provider = $this->providerAnswering(new MockResponse('[{"date":"2026-12-02","base":"EUR","quote":"USD","rate":1.0856},{"date":"2026-12-01","base":"EUR","quote":"USD","rate":1.0907}]'));

        $rates = $provider->ratesBetween(Currency::of('EUR'), Currency::of('USD'), self::day('2026-11-30'), self::day('2026-12-02'));

        self::assertSame(['1.0907', '1.0856'], array_map(static fn(ExchangeRate $rate): string => $rate->rate(), $rates));
    }

    public function testOnlyTheDayOfTheBoundsCounts(): void
    {
        $provider = $this->providerAnswering(new MockResponse(self::fixture('rates-eur-usd.json')));

        $rates = $provider->ratesBetween(
            Currency::of('EUR'),
            Currency::of('USD'),
            new \DateTimeImmutable('2026-11-01 23:00', new \DateTimeZone('Europe/Berlin')),
            new \DateTimeImmutable('2026-12-01 00:00', new \DateTimeZone('Europe/Berlin')),
        );

        self::assertStringContainsString('from=2026-11-01&to=2026-12-01', $this->requests[0]['url']);
        self::assertCount(22, $rates);
    }

    /**
     * @return iterable<string, array{MockResponse, string}>
     */
    public static function unsupportedPairs(): iterable
    {
        // Réponses réelles de /v2/rates pour KWD (jamais cotée par la BCE) et RUB (plus publiée)
        yield 'liste vide' => [new MockResponse('[]'), 'KWD'];
        yield 'not found' => [new MockResponse(self::fixture('not-found.json'), ['http_code' => 404]), 'KWD'];
        // Réponse réelle de /v2/rates?quotes=CHE
        yield 'invalid currency' => [new MockResponse(self::fixture('invalid-currency.json'), ['http_code' => 422]), 'CHE'];
    }

    #[DataProvider('unsupportedPairs')]
    public function testPairThatTheEcbDoesNotQuoteIsUnsupported(MockResponse $response, string $quote): void
    {
        $provider = $this->providerAnswering($response);

        $exception = $this->catchUnavailable($provider, 'EUR', $quote);

        self::assertInstanceOf(UnsupportedCurrency::class, $exception);
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function failingResponses(): iterable
    {
        yield 'server error' => [new MockResponse('{"message":"internal error"}', ['http_code' => 500])];
        yield 'service unavailable' => [new MockResponse('', ['http_code' => 503])];
        yield 'other client error' => [new MockResponse('{"status":422,"message":"invalid date"}', ['http_code' => 422])];
        yield 'transport error' => [new MockResponse('', ['error' => 'Could not resolve host: api.frankfurter.dev'])];
        yield 'invalid JSON' => [new MockResponse('<html>Bad Gateway</html>')];
        // Forme de /v2/rate (objet) au lieu de /v2/rates (liste)
        yield 'JSON object' => [new MockResponse('{"date":"2026-12-01","base":"EUR","quote":"USD","rate":1.0907}')];
        yield 'list of non objects' => [new MockResponse('[1.0907, 1.0856]')];
        yield 'missing rate' => [new MockResponse('[{"date":"2026-12-01","base":"EUR","quote":"USD"}]')];
        yield 'invalid date' => [new MockResponse('[{"date":"2026-02-30","base":"EUR","quote":"USD","rate":1.0907}]')];
        yield 'rate that is not a number' => [new MockResponse('[{"date":"2026-12-01","base":"EUR","quote":"USD","rate":"1.0907"}]')];
        // Forme de expand=providers : objets imbriqués
        yield 'nested rates' => [new MockResponse('[{"date":"2026-12-01","base":"EUR","quote":"USD","rate":1.0907,"providers":[{"key":"ECB","rate":1.0907}]}]')];
        yield 'another quote currency' => [new MockResponse('[{"date":"2026-12-01","base":"EUR","quote":"GBP","rate":0.8571}]')];
        yield 'rate too precise for the domain' => [new MockResponse('[{"date":"2026-12-01","base":"EUR","quote":"USD","rate":0.0000499350001}]')];
        // Seul le taux d'avant la période : rien à montrer
        yield 'no rate within the period' => [new MockResponse('[{"date":"2026-10-30","base":"EUR","quote":"USD","rate":1.1172}]')];
    }

    #[DataProvider('failingResponses')]
    public function testFailingResponseMeansUnavailableRates(MockResponse $response): void
    {
        $provider = $this->providerAnswering($response);

        $exception = $this->catchUnavailable($provider, 'EUR', 'USD');

        self::assertNotInstanceOf(UnsupportedCurrency::class, $exception);
        self::assertSame('No exchange rate is available from EUR to USD.', $exception->getMessage());
        self::assertNotNull($exception->getPrevious());
    }

    public function testTimeoutMeansUnavailableRates(): void
    {
        // Une chaîne vide dans le corps simule un délai d'inactivité dépassé
        $provider = $this->providerAnswering(new MockResponse(['']));

        $exception = $this->catchUnavailable($provider, 'EUR', 'USD');

        self::assertInstanceOf(TransportException::class, $exception->getPrevious());
    }

    public function testSameCurrencyIsRefusedWithoutCallingFrankfurter(): void
    {
        $provider = $this->providerAnswering(new MockResponse(self::fixture('rates-eur-usd.json')));

        $exception = $this->catchUnavailable($provider, 'EUR', 'EUR');

        self::assertNotInstanceOf(UnsupportedCurrency::class, $exception);
        self::assertSame([], $this->requests);
    }

    private function providerAnswering(MockResponse $response): FrankfurterRateHistoryProvider
    {
        $client = new MockHttpClient(function (string $method, string $url) use ($response): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url];

            return $response;
        }, self::BASE_URI);

        return new FrankfurterRateHistoryProvider($client);
    }

    private function catchUnavailable(FrankfurterRateHistoryProvider $provider, string $base, string $quote): ExchangeRateUnavailable
    {
        try {
            $provider->ratesBetween(Currency::of($base), Currency::of($quote), self::day('2026-11-01'), self::day('2026-12-01'));
        } catch (ExchangeRateUnavailable $exception) {
            return $exception;
        }

        self::fail('ExchangeRateUnavailable was not thrown.');
    }

    private static function day(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date, new \DateTimeZone('UTC'));
    }

    private static function fixture(string $name): string
    {
        $content = file_get_contents(\dirname(__DIR__, 4) . '/Fixtures/Frankfurter/' . $name);
        self::assertIsString($content);

        return $content;
    }
}
