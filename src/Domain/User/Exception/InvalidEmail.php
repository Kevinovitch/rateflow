<?php

declare(strict_types=1);

namespace App\Domain\User\Exception;

use App\Domain\Exception\DomainException;

final class InvalidEmail extends DomainException
{
    public static function malformed(string $value): self
    {
        return new self(sprintf('"%s" is not a valid email address.', $value));
    }
}
