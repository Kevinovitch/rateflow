<?php

declare(strict_types=1);

namespace App\Domain\Money\Exception;

use App\Domain\Exception\DomainException;
use App\Domain\Money\Currency;

final class InvalidCurrencyName extends DomainException
{
    public static function blank(Currency $currency): self
    {
        return new self(sprintf('The name of currency %s must not be blank.', $currency->code()));
    }
}
