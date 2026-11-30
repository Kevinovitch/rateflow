<?php

declare(strict_types=1);

namespace App\Domain\Money\Exception;

use App\Domain\Exception\DomainException;
use App\Domain\Money\Currency;

final class InvalidExchangeRate extends DomainException
{
    public static function notDecimal(string $rate): self
    {
        return new self(sprintf('Exchange rate "%s" is not a decimal number (expected digits with an optional "." separator, e.g. "1.0842").', $rate));
    }

    public static function notPositive(string $rate): self
    {
        return new self(sprintf('Exchange rate "%s" must be strictly positive.', $rate));
    }

    public static function tooPrecise(string $rate, int $maxDecimals): self
    {
        return new self(sprintf('Exchange rate "%s" has more than %d decimals.', $rate, $maxDecimals));
    }

    public static function sameCurrency(Currency $currency): self
    {
        return new self(sprintf('An exchange rate needs two different currencies, got %s twice.', $currency->code()));
    }
}
