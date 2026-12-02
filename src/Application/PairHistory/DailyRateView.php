<?php

declare(strict_types=1);

namespace App\Application\PairHistory;

use App\Domain\Money\ExchangeRate;

/**
 * Modèle de lecture d'un taux publié : sa date (YYYY-MM-DD) et le taux en chaîne décimale exacte,
 * jamais en float (docs/adr/0010-precision-des-taux-de-change.md).
 */
final readonly class DailyRateView
{
    public function __construct(
        public string $date,
        public string $rate,
    ) {}

    public static function of(ExchangeRate $rate): self
    {
        return new self($rate->date()->format('Y-m-d'), $rate->rate());
    }
}
