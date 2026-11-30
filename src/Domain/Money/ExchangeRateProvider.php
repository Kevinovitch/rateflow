<?php

declare(strict_types=1);

namespace App\Domain\Money;

use App\Domain\Money\Exception\ExchangeRateUnavailable;

/**
 * Source des taux de change.
 */
interface ExchangeRateProvider
{
    /**
     * Taux le plus récent connu pour convertir la devise de base vers la devise de cotation.
     *
     * Le taux renvoyé a exactement cette base et cette cotation. Pour deux devises identiques,
     * il n'existe pas de taux (ExchangeRate les refuse) : la conversion à l'identique
     * relève de l'appelant.
     *
     * @throws ExchangeRateUnavailable si aucun taux n'est disponible pour cette paire, quelle qu'en soit la raison
     */
    public function rateFor(Currency $base, Currency $quote): ExchangeRate;
}
