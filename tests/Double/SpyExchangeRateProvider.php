<?php

declare(strict_types=1);

namespace App\Tests\Double;

use App\Domain\Money\Currency;
use App\Domain\Money\Exception\ExchangeRateUnavailable;
use App\Domain\Money\ExchangeRate;
use App\Domain\Money\ExchangeRateProvider;

/**
 * Fournisseur décoré par les tests du cache : compte ses appels et peut tomber en panne.
 *
 * Sans panne, répond comme InMemoryExchangeRateProvider avec les taux fournis.
 */
final class SpyExchangeRateProvider implements ExchangeRateProvider
{
    public int $calls = 0;

    private InMemoryExchangeRateProvider $rates;

    private ?ExchangeRateUnavailable $failure = null;

    public function __construct(ExchangeRate ...$rates)
    {
        $this->rates = new InMemoryExchangeRateProvider(...$rates);
    }

    public function add(ExchangeRate $rate): void
    {
        $this->rates->add($rate);
    }

    /**
     * Chaque appel suivant lève cette exception (null : fin de la panne).
     */
    public function failWith(?ExchangeRateUnavailable $failure): void
    {
        $this->failure = $failure;
    }

    public function rateFor(Currency $base, Currency $quote): ExchangeRate
    {
        ++$this->calls;

        if (null !== $this->failure) {
            throw $this->failure;
        }

        return $this->rates->rateFor($base, $quote);
    }
}
