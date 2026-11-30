<?php

declare(strict_types=1);

namespace App\Domain\Money\Exception;

use App\Domain\Exception\DomainException;
use App\Domain\Money\Currency;

final class CurrencyMismatch extends DomainException
{
    public static function cannotConvert(Currency $given, Currency $expected): self
    {
        return new self(sprintf('Cannot convert an amount in %s with a rate whose base currency is %s.', $given->code(), $expected->code()));
    }
}
