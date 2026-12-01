<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Currency;

use App\Application\Currency\CurrencyView;
use App\Application\Currency\ListCurrencies;
use App\Application\Currency\ListCurrenciesHandler;
use App\Domain\Money\Currency;
use App\Domain\Money\Exception\CurrencyCatalogUnavailable;
use App\Domain\Money\NamedCurrency;
use App\Tests\Double\InMemoryCurrencyCatalog;
use App\Tests\Double\SpyCurrencyCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ListCurrenciesHandlerTest extends TestCase
{
    private ListCurrenciesHandler $handler;

    protected function setUp(): void
    {
        // Volontairement dans le désordre : le tri relève du handler
        $this->handler = new ListCurrenciesHandler(new InMemoryCurrencyCatalog(
            self::named('USD', 'United States Dollar'),
            self::named('EUR', 'Euro'),
            self::named('AUD', 'Australian Dollar'),
            self::named('ISK', 'Icelandic Króna'),
            self::named('PLN', 'Polish Złoty'),
            self::named('CAD', 'Canadian Dollar'),
        ));
    }

    public function testListsEveryCurrencySortedByCodeAsReadModels(): void
    {
        $views = ($this->handler)(new ListCurrencies());

        self::assertEquals(
            [
                new CurrencyView('AUD', 'Australian Dollar'),
                new CurrencyView('CAD', 'Canadian Dollar'),
                new CurrencyView('EUR', 'Euro'),
                new CurrencyView('ISK', 'Icelandic Króna'),
                new CurrencyView('PLN', 'Polish Złoty'),
                new CurrencyView('USD', 'United States Dollar'),
            ],
            $views,
        );
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function emptySearches(): iterable
    {
        yield 'absente' => [null];
        yield 'vide' => [''];
        yield 'blancs seuls' => ['   '];
    }

    #[DataProvider('emptySearches')]
    public function testEmptySearchListsEverything(?string $search): void
    {
        self::assertSame(['AUD', 'CAD', 'EUR', 'ISK', 'PLN', 'USD'], $this->codes(new ListCurrencies($search)));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function searches(): iterable
    {
        yield 'dans le nom (scénario du ticket)' => ['dol', ['AUD', 'CAD', 'USD']];
        yield 'nom, casse différente' => ['DOLLAR', ['AUD', 'CAD', 'USD']];
        yield 'code exact, en minuscules' => ['usd', ['USD']];
        yield 'partie du code' => ['U', ['AUD', 'EUR', 'USD']];
        yield 'code ou nom' => ['eu', ['EUR']];
        yield 'blancs autour ignorés' => ['  euro ', ['EUR']];
        yield 'blancs à l\'intérieur conservés' => ['united states', ['USD']];
        yield 'lettre accentuée, casse différente' => ['KRÓNA', ['ISK']];
        yield 'lettre non ASCII' => ['złoty', ['PLN']];
        yield 'aucune correspondance' => ['xyz', []];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('searches')]
    public function testSearchMatchesCodeOrNameWhateverTheCase(string $search, array $expected): void
    {
        self::assertSame($expected, $this->codes(new ListCurrencies($search)));
    }

    public function testCatalogFailureIsPassedOn(): void
    {
        $failure = CurrencyCatalogUnavailable::because();
        $catalog = new SpyCurrencyCatalog();
        $catalog->failWith($failure);

        $this->expectExceptionObject($failure);

        (new ListCurrenciesHandler($catalog))(new ListCurrencies());
    }

    /**
     * @return list<string>
     */
    private function codes(ListCurrencies $query): array
    {
        return array_map(static fn(CurrencyView $view): string => $view->code, ($this->handler)($query));
    }

    private static function named(string $code, string $name): NamedCurrency
    {
        return NamedCurrency::of(Currency::of($code), $name);
    }
}
