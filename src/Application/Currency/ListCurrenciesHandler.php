<?php

declare(strict_types=1);

namespace App\Application\Currency;

use App\Application\Bus\QueryHandler;
use App\Domain\Money\CurrencyCatalog;
use App\Domain\Money\Exception\CurrencyCatalogUnavailable;

/**
 * Liste les devises du catalogue, triées par code, filtrées par la recherche éventuelle.
 *
 * La recherche retient les devises dont le code ou le nom contient le texte cherché, sans tenir
 * compte de la casse, accents et alphabets non latins compris (fonctions mb_). Les blancs qui
 * l'entourent sont ignorés ; vide, elle retient tout.
 */
final readonly class ListCurrenciesHandler implements QueryHandler
{
    public function __construct(
        private CurrencyCatalog $catalog,
    ) {}

    /**
     * @return list<CurrencyView>
     *
     * @throws CurrencyCatalogUnavailable
     */
    public function __invoke(ListCurrencies $query): array
    {
        $views = array_map(CurrencyView::of(...), $this->catalog->currencies());

        $search = mb_strtolower(trim($query->search ?? ''));
        if ('' !== $search) {
            $views = array_values(array_filter(
                $views,
                static fn(CurrencyView $view): bool => str_contains(mb_strtolower($view->code), $search)
                    || str_contains(mb_strtolower($view->name), $search),
            ));
        }

        usort($views, static fn(CurrencyView $a, CurrencyView $b): int => strcmp($a->code, $b->code));

        return $views;
    }
}
