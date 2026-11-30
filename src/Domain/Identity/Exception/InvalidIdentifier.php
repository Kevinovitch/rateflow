<?php

declare(strict_types=1);

namespace App\Domain\Identity\Exception;

use App\Domain\Exception\DomainException;

final class InvalidIdentifier extends DomainException
{
    public static function notAUuid(string $identifierName, string $value): self
    {
        return new self(sprintf('%s "%s" is not a valid UUID.', $identifierName, $value));
    }
}
