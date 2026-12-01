<?php

declare(strict_types=1);

namespace App\Application\Bus;

/**
 * Bus de queries, synchrone : la query est traitée par son unique handler et son résultat est rendu
 * à l'appelant (docs/adr/0012-messenger-bus-de-queries.md).
 *
 * Port propre à l'orchestration (docs/adr/0003-ports-et-doublures-en-memoire.md).
 */
interface QueryBus
{
    /**
     * Les exceptions levées par le handler sont relancées telles quelles, sans enveloppe.
     *
     * @template TResult
     *
     * @param Query<TResult> $query
     *
     * @return TResult
     */
    public function ask(Query $query): mixed;
}
