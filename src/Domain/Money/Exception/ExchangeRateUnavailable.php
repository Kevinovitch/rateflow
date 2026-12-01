<?php

declare(strict_types=1);

namespace App\Domain\Money\Exception;

use App\Domain\Exception\DomainException;
use App\Domain\Money\Currency;

/**
 * Aucun taux n'est disponible pour la paire, quelle qu'en soit la raison (contrat d'ExchangeRateProvider).
 *
 * Non finale : les sous-classes précisent une cause sans sortir du contrat du port.
 */
class ExchangeRateUnavailable extends DomainException
{
    public static function forPair(Currency $base, Currency $quote, ?\Throwable $previous = null): self
    {
        return new self(
            sprintf('No exchange rate is available from %s to %s.', $base->code(), $quote->code()),
            previous: $previous,
        );
    }
}
