<?php

declare(strict_types=1);

namespace App\Tests\Double;

use App\Domain\Money\CurrencyCatalog;
use App\Domain\Money\NamedCurrency;

/**
 * Ne connaît que les devises fournies par le test, dans l'ordre où il les a fournies.
 */
final class InMemoryCurrencyCatalog implements CurrencyCatalog
{
    /** @var array<string, NamedCurrency> indexées par code */
    private array $currencies = [];

    public function __construct(NamedCurrency ...$currencies)
    {
        foreach ($currencies as $currency) {
            $this->currencies[$currency->currency()->code()] = $currency;
        }
    }

    public function currencies(): array
    {
        return array_values($this->currencies);
    }
}
