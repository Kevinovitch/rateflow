<?php

declare(strict_types=1);

namespace App\Application\Bus;

/**
 * Demande d'action envoyée sur le bus de commandes (docs/adr/0014-bus-de-commandes-et-d-evenements.md).
 *
 * Interface de marquage : TResult est le type du résultat de son handler, que CommandBus::dispatch()
 * renvoie. Écart assumé au CQRS strict : une commande peut renvoyer son résultat (ADR 0014).
 *
 * @template-covariant TResult
 */
interface Command {}
