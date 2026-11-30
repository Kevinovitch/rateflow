<?php

declare(strict_types=1);

namespace App\Tests\Double;

use App\Domain\Money\Currency;
use App\Domain\Money\Exception\ExchangeRateUnavailable;
use App\Domain\Money\ExchangeRate;
use App\Domain\Money\ExchangeRateProvider;

/**
 * Ne connaît que les taux fournis par le test ; aucun taux inverse ni croisé n'est déduit.
 */
final class InMemoryExchangeRateProvider implements ExchangeRateProvider
{
    /** @var array<string, ExchangeRate> indexés par « BASE/COTATION » */
    private array $rates = [];

    public function __construct(ExchangeRate ...$rates)
    {
        foreach ($rates as $rate) {
            $this->add($rate);
        }
    }

    /**
     * Ajoute le taux, ou remplace celui de la même paire.
     */
    public function add(ExchangeRate $rate): void
    {
        $this->rates[self::key($rate->base(), $rate->quote())] = $rate;
    }

    public function rateFor(Currency $base, Currency $quote): ExchangeRate
    {
        return $this->rates[self::key($base, $quote)]
            ?? throw ExchangeRateUnavailable::forPair($base, $quote);
    }

    private static function key(Currency $base, Currency $quote): string
    {
        return $base->code() . '/' . $quote->code();
    }
}
