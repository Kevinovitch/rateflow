<?php

declare(strict_types=1);

namespace App\Application\History;

/**
 * Résultat d'une lecture de l'historique : les conversions demandées et le total des conversions
 * retenues par le filtre, toutes pages confondues.
 */
final readonly class ConversionHistorySlice
{
    /**
     * @param list<ConversionView> $conversions
     * @param int<0, max>          $total
     */
    public function __construct(
        public array $conversions,
        public int $total,
    ) {}
}
