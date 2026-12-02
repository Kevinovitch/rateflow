<?php

declare(strict_types=1);

namespace App\Application\PairHistory;

/**
 * Évolution d'une paire sur une période, en chaînes, hors du domaine.
 */
final readonly class PairHistoryView
{
    /**
     * @param string              $from   code ISO 4217 de la devise de base
     * @param string              $to     code ISO 4217 de la devise de cotation
     * @param string              $period 1W, 1M, 3M ou 1Y
     * @param list<DailyRateView> $rates  du plus ancien au plus récent, un par jour de publication
     */
    public function __construct(
        public string $from,
        public string $to,
        public string $period,
        public array $rates,
    ) {}
}
