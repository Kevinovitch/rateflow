<?php

declare(strict_types=1);

namespace App\Application\History;

use App\Domain\User\UserId;

/**
 * Conversions retenues par une lecture de l'historique : toujours celles d'un seul utilisateur,
 * restreintes par les critères donnés (null : pas de restriction).
 */
final readonly class ConversionHistoryFilter
{
    /**
     * @param string|null             $source          code de la devise source, comparé à l'identique
     * @param string|null             $target          code de la devise cible, comparé à l'identique
     * @param \DateTimeImmutable|null $performedFrom   instant de la conversion, borne incluse
     * @param \DateTimeImmutable|null $performedBefore instant de la conversion, borne exclue
     */
    public function __construct(
        public UserId $userId,
        public ?string $source = null,
        public ?string $target = null,
        public ?\DateTimeImmutable $performedFrom = null,
        public ?\DateTimeImmutable $performedBefore = null,
    ) {}
}
