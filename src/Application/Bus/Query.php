<?php

declare(strict_types=1);

namespace App\Application\Bus;

/**
 * Demande de lecture, sans effet de bord, envoyée sur le bus de queries (docs/adr/0012-messenger-bus-de-queries.md).
 *
 * Interface de marquage : TResult est le type du résultat de son handler, que QueryBus::ask() renvoie.
 *
 * @template-covariant TResult
 */
interface Query {}
