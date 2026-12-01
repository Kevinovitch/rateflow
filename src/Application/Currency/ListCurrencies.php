<?php

declare(strict_types=1);

namespace App\Application\Currency;

use App\Application\Bus\Query;

/**
 * Liste des devises, éventuellement filtrée (GET /api/v1/currencies, RFL-13).
 *
 * @implements Query<list<CurrencyView>>
 */
final readonly class ListCurrencies implements Query
{
    /**
     * @param string|null $search texte cherché dans le code ou le nom, sans tenir compte de la casse ;
     *                            null ou vide (blancs seuls compris) : toutes les devises
     */
    public function __construct(
        public ?string $search = null,
    ) {}
}
