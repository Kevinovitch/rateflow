<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Type;

use App\Domain\Conversion\ConversionId;
use App\Domain\Identity\Exception\InvalidIdentifier;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\GuidType;

/**
 * ConversionId stocké en UUID natif (PostgreSQL : colonne uuid).
 */
final class ConversionIdType extends GuidType
{
    public const string NAME = 'conversion_id';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?ConversionId
    {
        if (null === $value || $value instanceof ConversionId) {
            return $value;
        }

        try {
            return ConversionId::fromString(ValueConversion::toString($value, self::NAME));
        } catch (InvalidIdentifier $exception) {
            throw ValueConversion::failed($value, self::NAME, $exception);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if (!$value instanceof ConversionId) {
            throw ValueConversion::unexpectedType($value, self::NAME, ConversionId::class);
        }

        return $value->toString();
    }
}
