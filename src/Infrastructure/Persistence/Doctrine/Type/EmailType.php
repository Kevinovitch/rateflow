<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Type;

use App\Domain\User\Email;
use App\Domain\User\Exception\InvalidEmail;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\StringType;

/**
 * Email stockée sous sa forme normalisée (minuscules) : l'index unique suffit à garantir
 * l'unicité sans tenir compte de la casse.
 */
final class EmailType extends StringType
{
    public const string NAME = 'email';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?Email
    {
        if (null === $value || $value instanceof Email) {
            return $value;
        }

        try {
            return Email::fromString(ValueConversion::toString($value, self::NAME));
        } catch (InvalidEmail $exception) {
            throw ValueConversion::failed($value, self::NAME, $exception);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if (!$value instanceof Email) {
            throw ValueConversion::unexpectedType($value, self::NAME, Email::class);
        }

        return $value->toString();
    }
}
