<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Type;

use App\Domain\User\Exception\InvalidPasswordHash;
use App\Domain\User\HashedPassword;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\StringType;

final class HashedPasswordType extends StringType
{
    public const string NAME = 'hashed_password';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?HashedPassword
    {
        if (null === $value || $value instanceof HashedPassword) {
            return $value;
        }

        try {
            return HashedPassword::fromString(ValueConversion::toString($value, self::NAME));
        } catch (InvalidPasswordHash $exception) {
            throw ValueConversion::failed($value, self::NAME, $exception);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if (!$value instanceof HashedPassword) {
            throw ValueConversion::unexpectedType($value, self::NAME, HashedPassword::class);
        }

        return $value->toString();
    }
}
