<?php

declare(strict_types=1);

namespace App\Application\PairHistory;

use App\Application\Bus\Query;

/**
 * Évolution du taux d'une paire sur une période (GET /api/v1/rates/{from}/{to}/history, RFL-31).
 *
 * Valeurs reçues, en chaînes, pas encore validées : le handler les vérifie et signale chaque
 * paramètre refusé (InvalidPairHistoryQuery).
 *
 * @implements Query<PairHistoryView>
 */
final readonly class GetPairHistory implements Query
{
    public const string FROM = 'from';
    public const string TO = 'to';
    public const string PERIOD = 'period';

    /**
     * @param string $from   code ISO 4217 de la devise de base
     * @param string $to     code ISO 4217 de la devise de cotation
     * @param string $period 1W, 1M, 3M ou 1Y (App\Domain\Money\Period) ; vide si absent
     */
    public function __construct(
        public string $from,
        public string $to,
        public string $period,
    ) {}
}
