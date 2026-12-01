<?php

declare(strict_types=1);

namespace App\Domain\Money\Exception;

use App\Domain\Exception\DomainException;

/**
 * La liste des devises ne peut pas être obtenue, quelle qu'en soit la raison (contrat de CurrencyCatalog).
 *
 * Pendant d'ExchangeRateUnavailable pour la liste des devises : un adaptateur peut joindre la cause
 * comme exception précédente.
 */
final class CurrencyCatalogUnavailable extends DomainException
{
    public static function because(?\Throwable $previous = null): self
    {
        return new self('The list of currencies is not available.', previous: $previous);
    }
}
