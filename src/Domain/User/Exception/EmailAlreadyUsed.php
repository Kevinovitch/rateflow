<?php

declare(strict_types=1);

namespace App\Domain\User\Exception;

use App\Domain\Exception\DomainException;
use App\Domain\User\Email;

/**
 * Une adresse e-mail n'appartient qu'à un seul utilisateur.
 */
final class EmailAlreadyUsed extends DomainException
{
    public static function byAnotherUser(Email $email, ?\Throwable $previous = null): self
    {
        return new self(sprintf('The email address "%s" is already used.', $email->toString()), previous: $previous);
    }
}
