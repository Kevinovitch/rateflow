<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Type;

use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;

/**
 * Erreurs de conversion communes aux types Doctrine des value objects.
 */
final class ValueConversion
{
    /**
     * Empêche l'instanciation : classe utilitaire, uniquement des méthodes statiques.
     */
    private function __construct() {}

    /**
     * @throws ConversionException si la valeur lue en base n'est pas une chaîne
     */
    public static function toString(mixed $value, string $type): string
    {
        if (!\is_string($value)) {
            throw InvalidType::new($value, $type, ['null', 'string']);
        }

        return $value;
    }

    public static function failed(mixed $value, string $type, \Throwable $previous): ConversionException
    {
        return ValueNotConvertible::new($value, $type, $previous->getMessage(), $previous);
    }

    /**
     * @param class-string $expected
     */
    public static function unexpectedType(mixed $value, string $type, string $expected): ConversionException
    {
        return InvalidType::new($value, $type, ['null', $expected]);
    }
}
