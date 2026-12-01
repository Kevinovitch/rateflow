<?php

declare(strict_types=1);

namespace App\Tests\Double;

use App\Domain\Money\CurrencyCatalog;
use App\Domain\Money\Exception\CurrencyCatalogUnavailable;
use App\Domain\Money\NamedCurrency;

/**
 * Catalogue décoré par les tests du cache : compte ses appels et peut tomber en panne.
 *
 * Sans panne, répond comme InMemoryCurrencyCatalog avec les devises fournies.
 */
final class SpyCurrencyCatalog implements CurrencyCatalog
{
    public int $calls = 0;

    private InMemoryCurrencyCatalog $catalog;

    private ?CurrencyCatalogUnavailable $failure = null;

    public function __construct(NamedCurrency ...$currencies)
    {
        $this->catalog = new InMemoryCurrencyCatalog(...$currencies);
    }

    /**
     * Les devises des appels suivants.
     */
    public function replaceWith(NamedCurrency ...$currencies): void
    {
        $this->catalog = new InMemoryCurrencyCatalog(...$currencies);
    }

    /**
     * Chaque appel suivant lève cette exception (null : fin de la panne).
     */
    public function failWith(?CurrencyCatalogUnavailable $failure): void
    {
        $this->failure = $failure;
    }

    public function currencies(): array
    {
        ++$this->calls;

        if (null !== $this->failure) {
            throw $this->failure;
        }

        return $this->catalog->currencies();
    }
}
