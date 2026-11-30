<?php

declare(strict_types=1);

namespace App\Domain\Money\Exception;

use App\Domain\Exception\DomainException;

final class InvalidCurrency extends DomainException
{
    public static function unknownCode(string $code, ?\Throwable $previous = null): self
    {
        return new self(
            sprintf('"%s" is not a current ISO 4217 currency code (three uppercase letters, e.g. "EUR").', $code),
            previous: $previous,
        );
    }
}
