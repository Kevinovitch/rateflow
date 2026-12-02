<?php

declare(strict_types=1);

namespace App\Application\History;

/**
 * Lecture de l'historique des conversions (RFL-16), côté lecture du CQRS
 * (docs/adr/0016-lecture-de-l-historique-des-conversions.md).
 *
 * Distinct du port d'écriture ConversionHistory (Domain, ajout seul, ADR 0015) : il rend des
 * modèles de lecture de l'Application, montants et taux en chaînes, sans reconstituer d'entité.
 *
 * Port propre à l'orchestration (docs/adr/0003-ports-et-doublures-en-memoire.md).
 */
interface ConversionHistoryReader
{
    /**
     * Conversions d'un utilisateur retenues par le filtre, de la plus récente à la plus ancienne
     * (instant de la conversion décroissant, puis identifiant décroissant : un ordre total, stable
     * d'une page à l'autre), à partir de $offset et au plus $limit ; avec le nombre total de
     * conversions retenues, toutes pages confondues.
     *
     * @param int<0, max> $offset
     * @param int<1, max> $limit
     */
    public function read(ConversionHistoryFilter $filter, int $offset, int $limit): ConversionHistorySlice;
}
