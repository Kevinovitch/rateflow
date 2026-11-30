<?php

declare(strict_types=1);

namespace App\Domain\Money\Exception;

use App\Domain\Exception\DomainException;
use App\Domain\Money\Currency;

final class ExchangeRateUnavailable extends DomainException
{
    public static function forPair(Currency $base, Currency $quote, ?\Throwable $previous = null): self
    {
        return new self(
            sprintf('No exchange rate is available from %s to %s.', $base->code(), $quote->code()),
            previous: $previous,
        );
    }
}
