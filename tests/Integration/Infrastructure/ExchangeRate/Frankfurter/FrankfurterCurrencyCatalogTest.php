<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\ExchangeRate\Frankfurter;

use App\Domain\Money\CurrencyCatalog;
use App\Domain\Money\Exception\CurrencyCatalogUnavailable;
use App\Domain\Money\NamedCurrency;
use App\Infrastructure\ExchangeRate\Frankfurter\FrankfurterCurrencyCatalog;
use App\Tests\Contract\CurrencyCatalogContractTest;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Adaptateur face à un MockHttpClient : aucun appel réseau. Le corps de réponse de référence est
 * celui de l'API réelle (tests/Fixtures/Frankfurter/currencies.json, GET /v2/currencies?providers=ecb,
 * ADR 0013).
 */
final class FrankfurterCurrencyCatalogTest extends CurrencyCatalogContractTest
{
    private const string BASE_URI = 'https://api.frankfurter.dev/v2/';

    /** @var list<array{method: string, url: string}> */
    private array $requests = [];

    protected function createCatalog(NamedCurrency $first, NamedCurrency ...$others): CurrencyCatalog
    {
        $body = [];
        foreach ([$first, ...$others] as $currency) {
            $body[] = self::entry($currency->currency()->code(), $currency->name());
        }

        return $this->catalogAnswering(self::response(...$body));
    }

    public function testMapsTheRealResponse(): void
    {
        $catalog = $this->catalogAnswering(new MockResponse(self::fixture('currencies.json')));

        $currencies = $catalog->currencies();

        self::assertCount(30, $currencies);
        $byCode = [];
        foreach ($currencies as $currency) {
            $byCode[$currency->currency()->code()] = $currency->name();
        }
        self::assertSame('Australian Dollar', $byCode['AUD'] ?? null);
        self::assertSame('United States Dollar', $byCode['USD'] ?? null);
        self::assertSame('Euro', $byCode['EUR'] ?? null);
        // Noms non ASCII conservés tels quels
        self::assertSame('Icelandic Króna', $byCode['ISK'] ?? null);
        self::assertSame('Polish Złoty', $byCode['PLN'] ?? null);
    }

    public function testLeavesOutCurrenciesTheEcbNoLongerPublishes(): void
    {
        // La réponse réelle liste 45 devises, dont 15 dont le dernier taux BCE est ancien
        $catalog = $this->catalogAnswering(new MockResponse(self::fixture('currencies.json')));

        $codes = array_map(static fn(NamedCurrency $currency): string => $currency->currency()->code(), $catalog->currencies());

        foreach (['ARS', 'BGN', 'CYP', 'DZD', 'EEK', 'GRD', 'HRK', 'LTL', 'LVL', 'MAD', 'MTL', 'RUB', 'SIT', 'SKK', 'TWD'] as $retired) {
            self::assertNotContains($retired, $codes);
        }
        self::assertSame(
            ['AUD', 'BRL', 'CAD', 'CHF', 'CNY', 'CZK', 'DKK', 'EUR', 'GBP', 'HKD', 'HUF', 'IDR', 'ILS', 'INR', 'ISK', 'JPY', 'KRW', 'MXN', 'MYR', 'NOK', 'NZD', 'PHP', 'PLN', 'RON', 'SEK', 'SGD', 'THB', 'TRY', 'USD', 'ZAR'],
            $codes,
        );
    }

    public function testKeepsTheLastPublicationOnASaturday(): void
    {
        // Un samedi, le dernier taux BCE date du vendredi : la date du jour écarterait tout
        $catalog = $this->catalogAnswering(self::response(
            self::entry('EUR', 'Euro', endDate: '2026-12-04'),
            self::entry('USD', 'United States Dollar', endDate: '2026-12-04'),
            self::entry('RUB', 'Russian Ruble', endDate: '2022-03-01'),
        ));

        $codes = array_map(static fn(NamedCurrency $currency): string => $currency->currency()->code(), $catalog->currencies());

        self::assertSame(['EUR', 'USD'], $codes);
    }

    public function testKeepsOnlyCurrencies(): void
    {
        // Sans providers=ecb, la v2 liste aussi des cryptoactifs et des métaux
        $catalog = $this->catalogAnswering(self::response(
            self::entry('EUR', 'Euro'),
            self::entry('XAU', 'Gold', type: 'metal'),
            self::entry('BTC', 'Bitcoin', type: 'crypto'),
        ));

        $currencies = $catalog->currencies();

        self::assertCount(1, $currencies);
        self::assertSame('EUR', $currencies[0]->currency()->code());
    }

    public function testRequestsTheCurrenciesEndpoint(): void
    {
        $catalog = $this->catalogAnswering(new MockResponse(self::fixture('currencies.json')));

        $catalog->currencies();

        self::assertSame([['method' => 'GET', 'url' => 'https://api.frankfurter.dev/v2/currencies?providers=ecb']], $this->requests);
    }

    public function testSkipsCodesTheDomainRefuses(): void
    {
        // FRF : devise retirée de la circulation ; XYZ : code inconnu ; GBP : nom vide
        $catalog = $this->catalogAnswering(self::response(
            self::entry('EUR', 'Euro'),
            self::entry('FRF', 'French Franc'),
            self::entry('XYZ', 'Unknown'),
            self::entry('GBP', ' '),
        ));

        $currencies = $catalog->currencies();

        self::assertCount(1, $currencies);
        self::assertSame('EUR', $currencies[0]->currency()->code());
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function failingResponses(): iterable
    {
        yield 'server error' => [new MockResponse('{"message":"internal error"}', ['http_code' => 500])];
        yield 'service unavailable' => [new MockResponse('', ['http_code' => 503])];
        // Réponse réelle d'un chemin inconnu (/v2/currencies/)
        yield 'not found' => [new MockResponse('{"status":404,"message":"not found"}', ['http_code' => 404])];
        yield 'transport error' => [new MockResponse('', ['error' => 'Could not resolve host: api.frankfurter.dev'])];
        yield 'invalid JSON' => [new MockResponse('<html>Bad Gateway</html>')];
        yield 'JSON that is not an object' => [new MockResponse('"currencies"')];
        // Forme de la v1
        yield 'JSON object' => [new MockResponse('{"EUR":"Euro","USD":"United States Dollar"}')];
        yield 'list of codes' => [new MockResponse('["EUR","USD"]')];
        // Réponse réelle de /v2/currencies?providers=inconnu
        yield 'empty list' => [new MockResponse('[]')];
        yield 'name that is not a string' => [self::response(self::entry('EUR', 'Euro'), ['iso_code' => 'USD', 'name' => ['en' => 'US Dollar'], 'type' => 'currency', 'end_date' => '2026-12-01'])];
        yield 'numeric code' => [self::response(['iso_code' => 978, 'name' => 'Euro', 'type' => 'currency', 'end_date' => '2026-12-01'])];
        yield 'missing type' => [self::response(['iso_code' => 'EUR', 'name' => 'Euro', 'end_date' => '2026-12-01'])];
        yield 'missing end date' => [self::response(['iso_code' => 'EUR', 'name' => 'Euro', 'type' => 'currency'])];
        yield 'invalid end date' => [self::response(self::entry('EUR', 'Euro', endDate: '2026-02-30'))];
        yield 'no supported currency' => [self::response(self::entry('FRF', 'French Franc'))];
        // La plus grande end_date est celle d'un code que le domaine refuse : rien ne reste
        yield 'only retired currencies at the latest date' => [self::response(self::entry('FRF', 'French Franc', endDate: '2026-12-02'), self::entry('EUR', 'Euro'))];
        yield 'only crypto-assets' => [self::response(self::entry('BTC', 'Bitcoin', type: 'crypto'))];
    }

    #[DataProvider('failingResponses')]
    public function testFailingResponseMeansUnavailableCatalog(MockResponse $response): void
    {
        $exception = $this->catchUnavailable($this->catalogAnswering($response));

        self::assertSame('The list of currencies is not available.', $exception->getMessage());
        self::assertNotNull($exception->getPrevious());
    }

    public function testTimeoutMeansUnavailableCatalog(): void
    {
        // Une chaîne vide dans le corps simule un délai d'inactivité dépassé
        $exception = $this->catchUnavailable($this->catalogAnswering(new MockResponse([''])));

        self::assertInstanceOf(TransportException::class, $exception->getPrevious());
        self::assertStringContainsString('timeout', $exception->getPrevious()->getMessage());
    }

    private function catalogAnswering(MockResponse $response): FrankfurterCurrencyCatalog
    {
        $client = new MockHttpClient(function (string $method, string $url) use ($response): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url];

            return $response;
        }, self::BASE_URI);

        return new FrankfurterCurrencyCatalog($client);
    }

    private function catchUnavailable(CurrencyCatalog $catalog): CurrencyCatalogUnavailable
    {
        try {
            $catalog->currencies();
        } catch (CurrencyCatalogUnavailable $exception) {
            return $exception;
        }

        self::fail('CurrencyCatalogUnavailable was not thrown.');
    }

    /**
     * Entrée de /v2/currencies, avec les champs que l'adaptateur ignore.
     *
     * @return array<string, ?string>
     */
    private static function entry(string $code, string $name, string $type = 'currency', string $endDate = '2026-12-01'): array
    {
        return ['iso_code' => $code, 'iso_numeric' => null, 'name' => $name, 'symbol' => $code, 'type' => $type, 'start_date' => '1999-01-04', 'end_date' => $endDate];
    }

    /**
     * @param array<string, mixed> ...$entries
     */
    private static function response(array ...$entries): MockResponse
    {
        return new MockResponse(json_encode($entries, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
    }

    private static function fixture(string $name): string
    {
        $content = file_get_contents(\dirname(__DIR__, 4) . '/Fixtures/Frankfurter/' . $name);
        self::assertIsString($content);

        return $content;
    }
}
