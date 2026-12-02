<?php

declare(strict_types=1);

namespace App\Application\History;

/**
 * Modèle de lecture d'une conversion de l'historique, en chaînes, hors du domaine. Aucun float.
 */
final readonly class ConversionView
{
    /**
     * @param string $id              identifiant (UUID)
     * @param string $sourceAmount    montant source à la précision de sa devise, par exemple « 100.00 »
     * @param string $source          code ISO 4217 de la devise source
     * @param string $convertedAmount montant converti à la précision de sa devise, par exemple « 108.50 » ou « 16234 » (JPY)
     * @param string $target          code ISO 4217 de la devise cible
     * @param string $rate            taux appliqué, sans zéro non significatif, par exemple « 1.085 » ou « 1 »
     * @param string $rateDate        date du taux, YYYY-MM-DD
     * @param string $performedAt     instant de la conversion, ISO 8601 en UTC, par exemple « 2026-11-15T22:30:00+00:00 »
     */
    public function __construct(
        public string $id,
        public string $sourceAmount,
        public string $source,
        public string $convertedAmount,
        public string $target,
        public string $rate,
        public string $rateDate,
        public string $performedAt,
    ) {}
}
