<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\ExchangeRate\Cache;

use App\Domain\Money\CurrencyCatalog;
use App\Domain\Money\NamedCurrency;
use App\Infrastructure\ExchangeRate\Cache\CachedCurrencyCatalog;
use App\Tests\Contract\CurrencyCatalogContractTest;
use App\Tests\Double\InMemoryCurrencyCatalog;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Le décorateur, cache vide, respecte le contrat du port (ADR 0003).
 */
final class CachedCurrencyCatalogContractTest extends CurrencyCatalogContractTest
{
    protected function createCatalog(NamedCurrency $first, NamedCurrency ...$others): CurrencyCatalog
    {
        return new CachedCurrencyCatalog(new InMemoryCurrencyCatalog($first, ...$others), new ArrayAdapter());
    }
}
