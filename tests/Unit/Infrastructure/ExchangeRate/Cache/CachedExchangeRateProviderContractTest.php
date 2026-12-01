<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\ExchangeRate\Cache;

use App\Domain\Money\ExchangeRate;
use App\Domain\Money\ExchangeRateProvider;
use App\Infrastructure\ExchangeRate\Cache\CachedExchangeRateProvider;
use App\Tests\Contract\ExchangeRateProviderContractTest;
use App\Tests\Double\FrozenClock;
use App\Tests\Double\InMemoryExchangeRateProvider;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Le décorateur, cache vide, respecte le contrat du port (ADR 0003).
 */
final class CachedExchangeRateProviderContractTest extends ExchangeRateProviderContractTest
{
    protected function createProvider(ExchangeRate ...$knownRates): ExchangeRateProvider
    {
        return new CachedExchangeRateProvider(
            new InMemoryExchangeRateProvider(...$knownRates),
            new ArrayAdapter(),
            new FrozenClock(new \DateTimeImmutable('2026-11-27 10:00', new \DateTimeZone('Europe/Berlin'))),
        );
    }
}
