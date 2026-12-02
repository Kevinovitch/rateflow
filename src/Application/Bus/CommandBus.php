<?php

declare(strict_types=1);

namespace App\Application\Bus;

/**
 * Bus de commandes, synchrone : la commande est traitée par son unique handler et son résultat est
 * rendu à l'appelant (docs/adr/0014-bus-de-commandes-et-d-evenements.md).
 *
 * Port propre à l'orchestration (docs/adr/0003-ports-et-doublures-en-memoire.md).
 */
interface CommandBus
{
    /**
     * Les exceptions levées par le handler sont relancées telles quelles, sans enveloppe.
     *
     * @template TResult
     *
     * @param Command<TResult> $command
     *
     * @return TResult
     */
    public function dispatch(Command $command): mixed;
}
