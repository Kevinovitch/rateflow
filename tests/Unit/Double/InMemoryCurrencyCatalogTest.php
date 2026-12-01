<?php

declare(strict_types=1);

namespace App\Tests\Unit\Double;

use App\Domain\Money\CurrencyCatalog;
use App\Domain\Money\NamedCurrency;
use App\Tests\Contract\CurrencyCatalogContractTest;
use App\Tests\Double\InMemoryCurrencyCatalog;

final class InMemoryCurrencyCatalogTest extends CurrencyCatalogContractTest
{
    protected function createCatalog(NamedCurrency $first, NamedCurrency ...$others): CurrencyCatalog
    {
        return new InMemoryCurrencyCatalog($first, ...$others);
    }
}
