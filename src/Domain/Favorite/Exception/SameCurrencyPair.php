<?php

declare(strict_types=1);

namespace App\Domain\Favorite\Exception;

use App\Domain\Exception\DomainException;
use App\Domain\Money\Currency;

/**
 * Une paire favorite relie deux devises distinctes (RFL-30).
 */
final class SameCurrencyPair extends DomainException
{
    public static function of(Currency $currency): self
    {
        return new self(sprintf('The source and target currencies must differ, both are "%s".', $currency->code()));
    }
}
