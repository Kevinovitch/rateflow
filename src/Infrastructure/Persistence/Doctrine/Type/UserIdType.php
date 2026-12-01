<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Type;

use App\Domain\Identity\Exception\InvalidIdentifier;
use App\Domain\User\UserId;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\GuidType;

/**
 * UserId stocké en UUID natif (PostgreSQL : colonne uuid).
 */
final class UserIdType extends GuidType
{
    public const string NAME = 'user_id';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?UserId
    {
        if (null === $value || $value instanceof UserId) {
            return $value;
        }

        try {
            return UserId::fromString(ValueConversion::toString($value, self::NAME));
        } catch (InvalidIdentifier $exception) {
            throw ValueConversion::failed($value, self::NAME, $exception);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if (!$value instanceof UserId) {
            throw ValueConversion::unexpectedType($value, self::NAME, UserId::class);
        }

        return $value->toString();
    }
}
