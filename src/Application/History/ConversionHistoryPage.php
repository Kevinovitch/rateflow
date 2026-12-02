<?php

declare(strict_types=1);

namespace App\Application\History;

/**
 * Page de l'historique rendue par ListConversions : ses conversions, le total des conversions
 * retenues par les filtres et la pagination appliquée (valeurs par défaut comprises).
 */
final readonly class ConversionHistoryPage
{
    /**
     * @param list<ConversionView> $conversions
     * @param int<0, max>          $totalItems
     * @param int<1, max>          $page
     * @param int<1, max>          $itemsPerPage
     */
    public function __construct(
        public array $conversions,
        public int $totalItems,
        public int $page,
        public int $itemsPerPage,
    ) {}
}
