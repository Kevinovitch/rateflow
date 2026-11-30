<?php

declare(strict_types=1);

namespace App\Domain\User\Exception;

use App\Domain\Exception\DomainException;

final class InvalidPasswordHash extends DomainException
{
    public static function empty(): self
    {
        return new self('A password hash cannot be empty.');
    }
}
