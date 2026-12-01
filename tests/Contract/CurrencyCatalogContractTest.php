<?php

declare(strict_types=1);

namespace App\Tests\Contract;

use App\Domain\Money\Currency;
use App\Domain\Money\CurrencyCatalog;
use App\Domain\Money\NamedCurrency;
use PHPUnit\Framework\TestCase;

/**
 * Comportement attendu de tout adaptateur de CurrencyCatalog (en mémoire, Frankfurter, cache...).
 *
 * Chaque adaptateur l'étend et fournit createCatalog(), qui renvoie un catalogue connaissant
 * exactement ces devises (au moins une ; pour un adaptateur distant : réponse simulée construite
 * à partir d'elles).
 */
abstract class CurrencyCatalogContractTest extends TestCase
{
    abstract protected function createCatalog(NamedCurrency $first, NamedCurrency ...$others): CurrencyCatalog;

    public function testListsEveryKnownCurrencyWithItsName(): void
    {
        $catalog = $this->createCatalog(
            self::named('USD', 'United States Dollar'),
            self::named('EUR', 'Euro'),
            self::named('ISK', 'Icelandic Króna'),
        );

        self::assertSame(
            ['EUR' => 'Euro', 'ISK' => 'Icelandic Króna', 'USD' => 'United States Dollar'],
            self::byCode($catalog->currencies()),
        );
    }

    public function testListsEachCurrencyOnce(): void
    {
        $catalog = $this->createCatalog(self::named('EUR', 'Euro'), self::named('GBP', 'British Pound'));

        $codes = array_map(static fn(NamedCurrency $currency): string => $currency->currency()->code(), $catalog->currencies());

        self::assertCount(2, $codes);
        self::assertSame(array_unique($codes), $codes);
    }

    public function testListsASingleCurrency(): void
    {
        $catalog = $this->createCatalog(self::named('JPY', 'Japanese Yen'));

        self::assertSame(['JPY' => 'Japanese Yen'], self::byCode($catalog->currencies()));
    }

    protected static function named(string $code, string $name): NamedCurrency
    {
        return NamedCurrency::of(Currency::of($code), $name);
    }

    /**
     * @param list<NamedCurrency> $currencies
     *
     * @return array<string, string> noms indexés par code, triés par code (l'ordre du port est libre)
     */
    private static function byCode(array $currencies): array
    {
        $byCode = [];
        foreach ($currencies as $currency) {
            $byCode[$currency->currency()->code()] = $currency->name();
        }
        ksort($byCode);

        return $byCode;
    }
}
