<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\ExchangeRate\Frankfurter;

use App\Domain\Money\Currency;
use App\Domain\Money\Exception\ExchangeRateUnavailable;
use App\Domain\Money\Exception\UnsupportedCurrency;
use App\Domain\Money\ExchangeRate;
use App\Domain\Money\ExchangeRateProvider;
use App\Infrastructure\ExchangeRate\Frankfurter\FrankfurterExchangeRateProvider;
use App\Tests\Contract\ExchangeRateProviderContractTest;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * Adaptateur face à un MockHttpClient : aucun appel réseau. Les corps de réponse reprennent
 * ceux de l'API v2 réelle, restreinte à la BCE (tests/Fixtures/Frankfurter, ADR 0013).
 */
final class FrankfurterExchangeRateProviderTest extends ExchangeRateProviderContractTest
{
    private const string BASE_URI = 'https://api.frankfurter.dev/v2/';

    /** @var list<array{method: string, url: string}> */
    private array $requests = [];

    /**
     * Simule Frankfurter connaissant exactement ces taux : 200 pour une paire connue, 404 sinon.
     */
    protected function createProvider(ExchangeRate ...$knownRates): ExchangeRateProvider
    {
        return $this->providerAnswering(static function (string $url) use ($knownRates): MockResponse {
            foreach ($knownRates as $rate) {
                $path = sprintf('/v2/rate/%s/%s', $rate->base()->code(), $rate->quote()->code());

                if ($path === parse_url($url, \PHP_URL_PATH)) {
                    // Le taux est écrit tel quel, comme un nombre JSON, sans passer par un float
                    return new MockResponse(sprintf(
                        '{"date":"%s","base":"%s","quote":"%s","rate":%s}',
                        $rate->date()->format('Y-m-d'),
                        $rate->base()->code(),
                        $rate->quote()->code(),
                        $rate->rate(),
                    ));
                }
            }

            return new MockResponse(self::fixture('not-found.json'), ['http_code' => 404]);
        });
    }

    public function testMapsTheResponseToAnExchangeRateDatedByFrankfurter(): void
    {
        $provider = $this->providerAnswering(new MockResponse(self::fixture('rate-eur-usd.json')));

        $rate = $provider->rateFor(Currency::of('EUR'), Currency::of('USD'));

        self::assertSame('EUR', $rate->base()->code());
        self::assertSame('USD', $rate->quote()->code());
        self::assertSame('1.0907', $rate->rate());
        self::assertEquals(new \DateTimeImmutable('2026-12-01', new \DateTimeZone('UTC')), $rate->date());
    }

    public function testRequestsLatestRateForThePair(): void
    {
        $provider = $this->providerAnswering(new MockResponse(self::fixture('rate-eur-usd.json')));

        $provider->rateFor(Currency::of('EUR'), Currency::of('USD'));

        self::assertSame([['method' => 'GET', 'url' => 'https://api.frankfurter.dev/v2/rate/EUR/USD?providers=ecb']], $this->requests);
    }

    public function testKeepsTheRateExactlyAsWritten(): void
    {
        // 0.1 + 0.2 en float donnerait 0.30000000000000004 : le taux ne doit jamais passer par un float
        $provider = $this->providerAnswering(new MockResponse('{"date":"2026-12-01","base":"EUR","quote":"GBP","rate":0.123457}'));

        self::assertSame('0.123457', $provider->rateFor(Currency::of('EUR'), Currency::of('GBP'))->rate());
    }

    public function testKeepsAPreciseRateWithoutRounding(): void
    {
        // Réponse réelle de /v2/rate/IDR/EUR?providers=ecb : 9 décimales, dans la limite de 12 (ADR 0010)
        $provider = $this->providerAnswering(new MockResponse(self::fixture('rate-idr-eur.json')));

        $rate = $provider->rateFor(Currency::of('IDR'), Currency::of('EUR'));

        self::assertSame('IDR', $rate->base()->code());
        self::assertSame('EUR', $rate->quote()->code());
        self::assertSame('0.000049935', $rate->rate());
        self::assertSame([['method' => 'GET', 'url' => 'https://api.frankfurter.dev/v2/rate/IDR/EUR?providers=ecb']], $this->requests);
    }

    public function testNotFoundMeansUnsupportedCurrency(): void
    {
        // Réponse réelle de /v2/rate/EUR/KWD?providers=ecb : la BCE ne cote pas le KWD
        $provider = $this->providerAnswering(new MockResponse(self::fixture('not-found.json'), ['http_code' => 404]));

        $exception = $this->catchUnavailable($provider, 'EUR', 'KWD');

        self::assertInstanceOf(UnsupportedCurrency::class, $exception);
        self::assertInstanceOf(ExceptionInterface::class, $exception->getPrevious());
    }

    public function testInvalidCurrencyMeansUnsupportedCurrency(): void
    {
        // Réponse réelle de /v2/rate/EUR/CHE?providers=ecb : code ISO 4217 (euro WIR) que Frankfurter ne connaît pas
        $provider = $this->providerAnswering(new MockResponse(self::fixture('invalid-currency.json'), ['http_code' => 422]));

        $exception = $this->catchUnavailable($provider, 'EUR', 'CHE');

        self::assertInstanceOf(UnsupportedCurrency::class, $exception);
        self::assertInstanceOf(ExceptionInterface::class, $exception->getPrevious());
    }

    public function testEmptyResponseMeansUnsupportedCurrency(): void
    {
        // Forme réelle d'une réponse sans taux (/v2/rates?base=EUR&quotes=RUB&providers=ecb)
        $provider = $this->providerAnswering(new MockResponse('[]'));

        self::assertInstanceOf(UnsupportedCurrency::class, $this->catchUnavailable($provider, 'EUR', 'RUB'));
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function failingResponses(): iterable
    {
        yield 'server error' => [new MockResponse('{"message":"internal error"}', ['http_code' => 500])];
        yield 'service unavailable' => [new MockResponse('', ['http_code' => 503])];
        // Réponse réelle de /v2/rate/EUR/USD?providers=ecb&date=2026-02-30 : 422 qui n'est pas « invalid currency »
        yield 'other client error' => [new MockResponse('{"status":422,"message":"invalid date"}', ['http_code' => 422])];
        yield 'client error without a readable body' => [new MockResponse('<html>Unprocessable</html>', ['http_code' => 422])];
        yield 'bad request' => [new MockResponse('{"status":400,"message":"bad request"}', ['http_code' => 400])];
        yield 'transport error' => [new MockResponse('', ['error' => 'Could not resolve host: api.frankfurter.dev'])];
        yield 'invalid JSON' => [new MockResponse('<html>Bad Gateway</html>')];
        yield 'JSON that is not an object' => [new MockResponse('"rate"')];
        // Forme de /v2/rates (liste) au lieu de /v2/rate (objet)
        yield 'JSON list' => [new MockResponse('[{"date":"2026-12-01","base":"EUR","quote":"USD","rate":1.0907}]')];
        yield 'empty object' => [new MockResponse('{}')];
        yield 'missing rate' => [new MockResponse('{"date":"2026-12-01","base":"EUR","quote":"USD"}')];
        yield 'missing quote' => [new MockResponse('{"date":"2026-12-01","base":"EUR","rate":1.0907}')];
        yield 'missing date' => [new MockResponse('{"base":"EUR","quote":"USD","rate":1.0907}')];
        yield 'invalid date' => [new MockResponse('{"date":"2026-02-30","base":"EUR","quote":"USD","rate":1.0907}')];
        yield 'rate that is not a number' => [new MockResponse('{"date":"2026-12-01","base":"EUR","quote":"USD","rate":"1.0907"}')];
        // Forme de expand=providers : un second « rate », imbriqué
        yield 'nested rates' => [new MockResponse('{"date":"2026-12-01","base":"EUR","quote":"USD","rate":1.0907,"providers":[{"key":"ECB","date":"2026-12-01","rate":1.0907}]}')];
        yield 'another base currency' => [new MockResponse('{"date":"2026-12-01","base":"USD","quote":"USD","rate":1.0907}')];
        yield 'another quote currency' => [new MockResponse('{"date":"2026-12-01","base":"EUR","quote":"GBP","rate":0.8571}')];
        // 13 décimales : au-delà de ExchangeRate::MAX_DECIMALS, refusé plutôt qu'arrondi (ADR 0010)
        yield 'rate too precise for the domain' => [new MockResponse('{"date":"2026-12-01","base":"EUR","quote":"USD","rate":0.0000499350001}')];
        yield 'rate in exponent notation' => [new MockResponse('{"date":"2026-12-01","base":"EUR","quote":"USD","rate":4.9935e-5}')];
    }

    #[DataProvider('failingResponses')]
    public function testFailingResponseMeansUnavailableRate(MockResponse $response): void
    {
        $provider = $this->providerAnswering($response);

        $exception = $this->catchUnavailable($provider, 'EUR', 'USD');

        self::assertNotInstanceOf(UnsupportedCurrency::class, $exception);
        self::assertSame('No exchange rate is available from EUR to USD.', $exception->getMessage());
        self::assertNotNull($exception->getPrevious());
    }

    public function testTimeoutMeansUnavailableRate(): void
    {
        // Une chaîne vide dans le corps simule un délai d'inactivité dépassé
        $provider = $this->providerAnswering(new MockResponse(['']));

        $exception = $this->catchUnavailable($provider, 'EUR', 'USD');

        self::assertNotInstanceOf(UnsupportedCurrency::class, $exception);
        self::assertInstanceOf(TransportException::class, $exception->getPrevious());
        self::assertStringContainsString('timeout', $exception->getPrevious()->getMessage());
    }

    public function testSameCurrencyIsRefusedWithoutCallingFrankfurter(): void
    {
        $provider = $this->providerAnswering(new MockResponse(self::fixture('rate-eur-usd.json')));

        $exception = $this->catchUnavailable($provider, 'EUR', 'EUR');

        self::assertNotInstanceOf(UnsupportedCurrency::class, $exception);
        self::assertSame([], $this->requests);
    }

    /**
     * @param MockResponse|callable(string): MockResponse $response réponse, ou fabrique de réponse selon l'URL
     */
    private function providerAnswering(MockResponse|callable $response): FrankfurterExchangeRateProvider
    {
        $client = new MockHttpClient(function (string $method, string $url) use ($response): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url];

            return $response instanceof MockResponse ? $response : $response($url);
        }, self::BASE_URI);

        return new FrankfurterExchangeRateProvider($client);
    }

    private function catchUnavailable(ExchangeRateProvider $provider, string $base, string $quote): ExchangeRateUnavailable
    {
        try {
            $provider->rateFor(Currency::of($base), Currency::of($quote));
        } catch (ExchangeRateUnavailable $exception) {
            return $exception;
        }

        self::fail('ExchangeRateUnavailable was not thrown.');
    }

    private static function fixture(string $name): string
    {
        $content = file_get_contents(\dirname(__DIR__, 4) . '/Fixtures/Frankfurter/' . $name);
        self::assertIsString($content);

        return $content;
    }
}
