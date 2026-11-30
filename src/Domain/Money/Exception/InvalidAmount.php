<?php

declare(strict_types=1);

namespace App\Domain\Money\Exception;

use App\Domain\Exception\DomainException;
use App\Domain\Money\Currency;

final class InvalidAmount extends DomainException
{
    public static function notDecimal(string $amount): self
    {
        return new self(sprintf('"%s" is not a decimal amount (expected digits with an optional "-" sign and "." separator, e.g. "12.50").', $amount));
    }

    public static function tooPrecise(string $amount, Currency $currency, int $fractionDigits, ?\Throwable $previous = null): self
    {
        return new self(
            sprintf('Amount "%s" has more than %d decimal(s), the precision of %s.', $amount, $fractionDigits, $currency->code()),
            previous: $previous,
        );
    }
}
