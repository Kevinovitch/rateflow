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
 * celui de l'API réelle (tests/Fixtures/Frankfurter/currencies.json, GET /v1/currencies).
 */
final class FrankfurterCurrencyCatalogTest extends CurrencyCatalogContractTest
{
    private const string BASE_URI = 'https://api.frankfurter.dev/v1/';

    /** @var list<array{method: string, url: string}> */
    private array $requests = [];

    protected function createCatalog(NamedCurrency $first, NamedCurrency ...$others): CurrencyCatalog
    {
        $body = [];
        foreach ([$first, ...$others] as $currency) {
            $body[$currency->currency()->code()] = $currency->name();
        }

        return $this->catalogAnswering(new MockResponse(json_encode($body, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE)));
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

    public function testRequestsTheCurrenciesEndpoint(): void
    {
        $catalog = $this->catalogAnswering(new MockResponse(self::fixture('currencies.json')));

        $catalog->currencies();

        self::assertSame([['method' => 'GET', 'url' => 'https://api.frankfurter.dev/v1/currencies']], $this->requests);
    }

    public function testSkipsCodesTheDomainRefuses(): void
    {
        // FRF : devise retirée de la circulation ; XYZ : code inconnu ; GBP : nom vide
        $catalog = $this->catalogAnswering(new MockResponse('{"EUR":"Euro","FRF":"French Franc","XYZ":"Unknown","GBP":" "}'));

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
        // Réponse réelle d'un chemin inconnu (/v1/currencies/)
        yield 'not found' => [new MockResponse('{"message":"not found"}', ['http_code' => 404])];
        yield 'transport error' => [new MockResponse('', ['error' => 'Could not resolve host: api.frankfurter.dev'])];
        yield 'invalid JSON' => [new MockResponse('<html>Bad Gateway</html>')];
        yield 'JSON that is not an object' => [new MockResponse('"currencies"')];
        yield 'JSON array' => [new MockResponse('["EUR","USD"]')];
        yield 'empty object' => [new MockResponse('{}')];
        yield 'name that is not a string' => [new MockResponse('{"EUR":"Euro","USD":{"name":"United States Dollar"}}')];
        yield 'numeric code' => [new MockResponse('{"978":"Euro"}')];
        yield 'no supported currency' => [new MockResponse('{"FRF":"French Franc"}')];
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

    private static function fixture(string $name): string
    {
        $content = file_get_contents(\dirname(__DIR__, 4) . '/Fixtures/Frankfurter/' . $name);
        self::assertIsString($content);

        return $content;
    }
}
