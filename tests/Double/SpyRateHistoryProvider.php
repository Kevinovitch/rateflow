<?php

declare(strict_types=1);

namespace App\Tests\Double;

use App\Domain\Money\Currency;
use App\Domain\Money\Exception\ExchangeRateUnavailable;
use App\Domain\Money\ExchangeRate;
use App\Domain\Money\RateHistoryProvider;

/**
 * Source des séries de taux pour les tests du handler et du cache : enregistre chaque appel et sert
 * les taux fournis compris entre les deux jours demandés, ou lève la panne choisie.
 */
final class SpyRateHistoryProvider implements RateHistoryProvider
{
    /** @var list<array{base: string, quote: string, firstDay: string, lastDay: string}> jours au format Y-m-d */
    public array $calls = [];

    /** @var list<ExchangeRate> */
    private array $rates;

    private ?ExchangeRateUnavailable $failure = null;

    public function __construct(ExchangeRate ...$rates)
    {
        $this->rates = array_values($rates);
    }

    public function callCount(): int
    {
        return \count($this->calls);
    }

    /**
     * Chaque appel suivant lève cette exception (null : fin de la panne).
     */
    public function failWith(?ExchangeRateUnavailable $failure): void
    {
        $this->failure = $failure;
    }

    public function ratesBetween(Currency $base, Currency $quote, \DateTimeImmutable $firstDay, \DateTimeImmutable $lastDay): array
    {
        $from = $firstDay->format('Y-m-d');
        $to = $lastDay->format('Y-m-d');
        $this->calls[] = ['base' => $base->code(), 'quote' => $quote->code(), 'firstDay' => $from, 'lastDay' => $to];

        if (null !== $this->failure) {
            throw $this->failure;
        }

        $rates = array_values(array_filter(
            $this->rates,
            static fn(ExchangeRate $rate): bool => $rate->base()->equals($base)
                && $rate->quote()->equals($quote)
                && $rate->date()->format('Y-m-d') >= $from
                && $rate->date()->format('Y-m-d') <= $to,
        ));

        if ([] === $rates) {
            throw ExchangeRateUnavailable::forPair($base, $quote);
        }

        return $rates;
    }
}
