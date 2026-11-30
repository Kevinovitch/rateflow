<?php

declare(strict_types=1);

namespace App\Tests\Unit\Double;

use App\Domain\Money\ExchangeRate;
use App\Domain\Money\ExchangeRateProvider;
use App\Tests\Contract\ExchangeRateProviderContractTest;
use App\Tests\Double\InMemoryExchangeRateProvider;

final class InMemoryExchangeRateProviderTest extends ExchangeRateProviderContractTest
{
    protected function createProvider(ExchangeRate ...$knownRates): ExchangeRateProvider
    {
        return new InMemoryExchangeRateProvider(...$knownRates);
    }
}
