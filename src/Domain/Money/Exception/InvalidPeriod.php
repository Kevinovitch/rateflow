<?php

declare(strict_types=1);

namespace App\Domain\Money\Exception;

use App\Domain\Exception\DomainException;

final class InvalidPeriod extends DomainException
{
    /**
     * @param non-empty-list<string> $supported
     */
    public static function unsupported(string $period, array $supported): self
    {
        return new self(sprintf('"%s" is not a supported period (expected one of %s).', $period, implode(', ', $supported)));
    }
}
