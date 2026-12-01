<?php

declare(strict_types=1);

namespace App\Domain\Money\Exception;

use App\Domain\Money\Currency;

/**
 * La source des taux ne cote pas l'une des deux devises : réessayer ne servirait à rien.
 *
 * Sous-classe d'ExchangeRateUnavailable : le contrat d'ExchangeRateProvider (« aucun taux
 * disponible, quelle qu'en soit la raison ») reste respecté par les appelants qui l'ignorent.
 */
final class UnsupportedCurrency extends ExchangeRateUnavailable
{
    public static function forPair(Currency $base, Currency $quote, ?\Throwable $previous = null): self
    {
        return new self(
            sprintf('No exchange rate is available from %s to %s. The rate source does not support this currency pair.', $base->code(), $quote->code()),
            previous: $previous,
        );
    }
}
