<?php

declare(strict_types=1);

namespace App\Application\Bus;

/**
 * Bus d'événements, synchrone : l'événement est remis à chacun de ses écouteurs, dans la requête
 * en cours ; sans écouteur, il est simplement ignoré (docs/adr/0014-bus-de-commandes-et-d-evenements.md).
 *
 * Port propre à l'orchestration (docs/adr/0003-ports-et-doublures-en-memoire.md) : l'émetteur
 * ignore qui écoute.
 */
interface EventBus
{
    /**
     * L'exception levée par un écouteur est relancée telle quelle, sans enveloppe.
     */
    public function publish(Event $event): void;
}
