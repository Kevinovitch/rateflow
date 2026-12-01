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
 * ceux de l'API réelle (tests/Fixtures/Frankfurter).
 */
final class FrankfurterExchangeRateProviderTest extends ExchangeRateProviderContractTest
{
    private const string BASE_URI = 'https://api.frankfurter.dev/v1/';

    /** @var list<array{method: string, url: string}> */
    private array $requests = [];

    /**
     * Simule Frankfurter connaissant exactement ces taux : 200 pour une paire connue, 404 sinon.
     */
    protected function createProvider(ExchangeRate ...$knownRates): ExchangeRateProvider
    {
        return $this->providerAnswering(static function (string $url) use ($knownRates): MockResponse {
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);

            foreach ($knownRates as $rate) {
                if ($rate->base()->code() === ($query['base'] ?? null) && $rate->quote()->code() === ($query['symbols'] ?? null)) {
                    return new MockResponse(json_encode([
                        'amount' => 1.0,
                        'base' => $rate->base()->code(),
                        'date' => $rate->date()->format('Y-m-d'),
                        'rates' => [$rate->quote()->code() => (float) $rate->rate()],
                    ], \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION));
                }
            }

            return new MockResponse(self::fixture('not-found.json'), ['http_code' => 404]);
        });
    }

    public function testMapsTheResponseToAnExchangeRateDatedByFrankfurter(): void
    {
        $provider = $this->providerAnswering(new MockResponse(self::fixture('latest-eur-usd.json')));

        $rate = $provider->rateFor(Currency::of('EUR'), Currency::of('USD'));

        self::assertSame('EUR', $rate->base()->code());
        self::assertSame('USD', $rate->quote()->code());
        self::assertSame('1.0907', $rate->rate());
        self::assertEquals(new \DateTimeImmutable('2026-12-01', new \DateTimeZone('UTC')), $rate->date());
    }

    public function testRequestsLatestRateForThePair(): void
    {
        $provider = $this->providerAnswering(new MockResponse(self::fixture('latest-eur-usd.json')));

        $provider->rateFor(Currency::of('EUR'), Currency::of('USD'));

        self::assertSame([['method' => 'GET', 'url' => 'https://api.frankfurter.dev/v1/latest?base=EUR&symbols=USD']], $this->requests);
    }

    public function testKeepsTheRateExactlyAsWritten(): void
    {
        // 0.1 + 0.2 en float donnerait 0.30000000000000004 : le taux ne doit jamais passer par un float
        $provider = $this->providerAnswering(new MockResponse('{"amount":1.0,"base":"EUR","date":"2026-12-01","rates":{"GBP":0.123457}}'));

        self::assertSame('0.123457', $provider->rateFor(Currency::of('EUR'), Currency::of('GBP'))->rate());
    }

    public function testKeepsAPreciseRateWithoutRounding(): void
    {
        // Réponse réelle de /latest?base=IDR&symbols=EUR : 9 décimales, dans la limite de 12 (ADR 0010)
        $provider = $this->providerAnswering(new MockResponse(self::fixture('latest-idr-eur.json')));

        $rate = $provider->rateFor(Currency::of('IDR'), Currency::of('EUR'));

        self::assertSame('IDR', $rate->base()->code());
        self::assertSame('EUR', $rate->quote()->code());
        self::assertSame('0.000049935', $rate->rate());
        self::assertSame([['method' => 'GET', 'url' => 'https://api.frankfurter.dev/v1/latest?base=IDR&symbols=EUR']], $this->requests);
    }

    public function testNotFoundMeansUnsupportedCurrency(): void
    {
        // Réponse réelle de /latest?base=EUR&symbols=KWD : Frankfurter ne cote pas le KWD
        $provider = $this->providerAnswering(new MockResponse(self::fixture('not-found.json'), ['http_code' => 404]));

        $exception = $this->catchUnavailable($provider, 'EUR', 'KWD');

        self::assertInstanceOf(UnsupportedCurrency::class, $exception);
        self::assertInstanceOf(ExceptionInterface::class, $exception->getPrevious());
    }

    public function testCurrencyMissingFromRatesMeansUnsupportedCurrency(): void
    {
        $provider = $this->providerAnswering(new MockResponse('{"amount":1.0,"base":"EUR","date":"2026-12-01","rates":{}}'));

        self::assertInstanceOf(UnsupportedCurrency::class, $this->catchUnavailable($provider, 'EUR', 'USD'));
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function failingResponses(): iterable
    {
        yield 'server error' => [new MockResponse('{"message":"internal error"}', ['http_code' => 500])];
        yield 'service unavailable' => [new MockResponse('', ['http_code' => 503])];
        // Réponse réelle de /latest?base=EUR&symbols=EUR
        yield 'other client error' => [new MockResponse('{"message":"bad currency pair"}', ['http_code' => 422])];
        yield 'transport error' => [new MockResponse('', ['error' => 'Could not resolve host: api.frankfurter.dev'])];
        yield 'invalid JSON' => [new MockResponse('<html>Bad Gateway</html>')];
        yield 'JSON that is not an object' => [new MockResponse('"latest"')];
        yield 'missing rates' => [new MockResponse('{"amount":1.0,"base":"EUR","date":"2026-12-01"}')];
        yield 'missing date' => [new MockResponse('{"amount":1.0,"base":"EUR","rates":{"USD":1.0907}}')];
        yield 'invalid date' => [new MockResponse('{"amount":1.0,"base":"EUR","date":"2026-02-30","rates":{"USD":1.0907}}')];
        yield 'rate that is not a number' => [new MockResponse('{"amount":1.0,"base":"EUR","date":"2026-12-01","rates":{"USD":"1.0907"}}')];
        yield 'rates that are not flat' => [new MockResponse('{"amount":1.0,"base":"EUR","date":"2026-12-01","rates":{"USD":{"rate":1.0907}}}')];
        yield 'another base currency' => [new MockResponse('{"amount":1.0,"base":"USD","date":"2026-12-01","rates":{"USD":1.0907}}')];
        // 13 décimales : au-delà de ExchangeRate::MAX_DECIMALS, refusé plutôt qu'arrondi (ADR 0010)
        yield 'rate too precise for the domain' => [new MockResponse('{"amount":1.0,"base":"EUR","date":"2026-12-01","rates":{"USD":0.0000499350001}}')];
        yield 'rate in exponent notation' => [new MockResponse('{"amount":1.0,"base":"EUR","date":"2026-12-01","rates":{"USD":4.9935e-5}}')];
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
        $provider = $this->providerAnswering(new MockResponse(self::fixture('latest-eur-usd.json')));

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
