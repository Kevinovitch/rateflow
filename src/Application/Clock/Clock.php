<?php

declare(strict_types=1);

namespace App\Application\Clock;

/**
 * Heure courante, fournie aux cas d'usage pour dater ce qu'ils créent.
 *
 * Port propre à l'orchestration (docs/adr/0003-ports-et-doublures-en-memoire.md) : remplacé
 * par une horloge figée dans les tests.
 */
interface Clock
{
    public function now(): \DateTimeImmutable;
}
