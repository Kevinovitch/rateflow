<?php

declare(strict_types=1);

namespace App\Domain\Money;

use App\Domain\Money\Exception\ExchangeRateUnavailable;
use App\Domain\Money\Exception\UnsupportedCurrency;

/**
 * Source des taux de change passés d'une paire (RFL-31).
 */
interface RateHistoryProvider
{
    /**
     * Taux publiés pour convertir la devise de base vers la devise de cotation, du premier au dernier
     * jour, tous deux inclus, du plus ancien au plus récent : un taux par jour de publication. Un jour
     * sans publication (week-end, jour férié) est absent, jamais comblé avec le taux de la veille.
     *
     * Chaque taux a exactement cette base et cette cotation, et sa date de publication. Seule la date
     * (Y-m-d) des deux jours compte, pas leur heure.
     *
     * @return non-empty-list<ExchangeRate>
     *
     * @throws UnsupportedCurrency     si la source ne cote pas la paire
     * @throws ExchangeRateUnavailable si aucun taux n'est disponible sur la période, pour toute autre raison
     */
    public function ratesBetween(Currency $base, Currency $quote, \DateTimeImmutable $firstDay, \DateTimeImmutable $lastDay): array;
}
