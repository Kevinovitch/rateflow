<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Type;

use App\Domain\Favorite\FavoritePairId;
use App\Domain\Identity\Exception\InvalidIdentifier;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\GuidType;

/**
 * FavoritePairId stocké en UUID natif (PostgreSQL : colonne uuid).
 */
final class FavoritePairIdType extends GuidType
{
    public const string NAME = 'favorite_pair_id';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?FavoritePairId
    {
        if (null === $value || $value instanceof FavoritePairId) {
            return $value;
        }

        try {
            return FavoritePairId::fromString(ValueConversion::toString($value, self::NAME));
        } catch (InvalidIdentifier $exception) {
            throw ValueConversion::failed($value, self::NAME, $exception);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if (!$value instanceof FavoritePairId) {
            throw ValueConversion::unexpectedType($value, self::NAME, FavoritePairId::class);
        }

        return $value->toString();
    }
}
