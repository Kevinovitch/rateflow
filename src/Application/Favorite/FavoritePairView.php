<?php

declare(strict_types=1);

namespace App\Application\Favorite;

use App\Domain\Favorite\FavoritePair;

/**
 * Modèle de lecture d'une paire favorite : les codes ISO 4217 de ses devises, hors du domaine.
 */
final readonly class FavoritePairView
{
    public function __construct(
        public string $source,
        public string $target,
    ) {}

    public static function of(FavoritePair $pair): self
    {
        return new self($pair->source()->code(), $pair->target()->code());
    }
}
