<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Type;

use App\Domain\Money\Currency;
use App\Domain\Money\Exception\InvalidCurrency;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\StringType;

/**
 * Currency stockée par son code ISO 4217 (trois lettres majuscules).
 */
final class CurrencyType extends StringType
{
    public const string NAME = 'currency';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?Currency
    {
        if (null === $value || $value instanceof Currency) {
            return $value;
        }

        try {
            return Currency::of(ValueConversion::toString($value, self::NAME));
        } catch (InvalidCurrency $exception) {
            throw ValueConversion::failed($value, self::NAME, $exception);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if (!$value instanceof Currency) {
            throw ValueConversion::unexpectedType($value, self::NAME, Currency::class);
        }

        return $value->code();
    }
}
