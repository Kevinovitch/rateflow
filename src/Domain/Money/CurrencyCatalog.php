<?php

declare(strict_types=1);

namespace App\Domain\Money;

use App\Domain\Money\Exception\CurrencyCatalogUnavailable;

/**
 * Devises proposées à la conversion, avec leur nom.
 */
interface CurrencyCatalog
{
    /**
     * Toutes les devises connues de la source des taux, chacune une seule fois, dans un ordre quelconque.
     *
     * @return list<NamedCurrency>
     *
     * @throws CurrencyCatalogUnavailable si la liste ne peut pas être obtenue, quelle qu'en soit la raison
     */
    public function currencies(): array;
}
