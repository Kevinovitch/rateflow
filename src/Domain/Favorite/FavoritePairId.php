<?php

declare(strict_types=1);

namespace App\Domain\Favorite;

use App\Domain\Identity\Exception\InvalidIdentifier;
use App\Domain\Identity\Uuid;

/**
 * Stringable : Doctrine ORM indexe ses entités par la représentation textuelle de leur
 * identifiant (docs/adr/0008-doctrine-orm-mapping-xml.md).
 */
final readonly class FavoritePairId implements \Stringable
{
    private function __construct(
        private string $value,
    ) {}

    /**
     * @throws InvalidIdentifier
     */
    public static function fromString(string $value): self
    {
        return new self(Uuid::canonical($value, 'FavoritePairId'));
    }

    /**
     * UUID en minuscules.
     */
    public function toString(): string
    {
        return $this->value;
    }

    /**
     * Identique à toString().
     */
    public function __toString(): string
    {
        return $this->value;
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
