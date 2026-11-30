<?php

declare(strict_types=1);

namespace App\Tests\Contract;

use App\Domain\Money\Currency;
use App\Domain\Money\Exception\ExchangeRateUnavailable;
use App\Domain\Money\ExchangeRate;
use App\Domain\Money\ExchangeRateProvider;
use PHPUnit\Framework\TestCase;

/**
 * Comportement attendu de tout adaptateur d'ExchangeRateProvider (en mémoire, Frankfurter...).
 *
 * Chaque adaptateur l'étend et fournit createProvider(), qui renvoie un fournisseur connaissant
 * exactement ces taux (pour un adaptateur distant : réponses simulées construites à partir d'eux).
 */
abstract class ExchangeRateProviderContractTest extends TestCase
{
    abstract protected function createProvider(ExchangeRate ...$knownRates): ExchangeRateProvider;

    public function testProvidesKnownRateForThePair(): void
    {
        $known = $this->rate('EUR', 'USD', '1.0842');
        $provider = $this->createProvider($known, $this->rate('EUR', 'GBP', '0.8321'));

        $rate = $provider->rateFor(Currency::of('EUR'), Currency::of('USD'));

        self::assertSame('EUR', $rate->base()->code());
        self::assertSame('USD', $rate->quote()->code());
        self::assertSame('1.0842', $rate->rate());
        self::assertEquals($known->date(), $rate->date());
    }

    public function testThrowsWhenRateIsUnknown(): void
    {
        $provider = $this->createProvider($this->rate('EUR', 'USD', '1.0842'));

        $this->expectException(ExchangeRateUnavailable::class);
        $this->expectExceptionMessage('No exchange rate is available from EUR to JPY.');

        $provider->rateFor(Currency::of('EUR'), Currency::of('JPY'));
    }

    public function testDoesNotDeduceInverseRate(): void
    {
        $provider = $this->createProvider($this->rate('EUR', 'USD', '1.0842'));

        $this->expectException(ExchangeRateUnavailable::class);

        $provider->rateFor(Currency::of('USD'), Currency::of('EUR'));
    }

    public function testThrowsForSameCurrency(): void
    {
        $provider = $this->createProvider($this->rate('EUR', 'USD', '1.0842'));

        $this->expectException(ExchangeRateUnavailable::class);

        $provider->rateFor(Currency::of('EUR'), Currency::of('EUR'));
    }

    private function rate(string $base, string $quote, string $rate): ExchangeRate
    {
        return ExchangeRate::of(Currency::of($base), Currency::of($quote), $rate, new \DateTimeImmutable('2026-11-27'));
    }
}
