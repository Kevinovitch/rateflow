<?php

declare(strict_types=1);

namespace App\Domain\Conversion\Exception;

use App\Domain\Exception\DomainException;
use App\Domain\Money\Money;

final class InconsistentConversion extends DomainException
{
    public static function convertedAmountDoesNotMatchRate(Money $source, Money $converted, string $rate, Money $expected): self
    {
        return new self(sprintf(
            'Converting %s %s at rate %s gives %s %s, not %s %s.',
            $source->amount(),
            $source->currency()->code(),
            $rate,
            $expected->amount(),
            $expected->currency()->code(),
            $converted->amount(),
            $converted->currency()->code(),
        ));
    }
}
