<?php

declare(strict_types=1);

namespace App\Application\User;

use App\Domain\User\Exception\EmailAlreadyUsed;
use App\Domain\User\Exception\InvalidEmail;

/**
 * Inscription refusée par le Domain, traduite par RegisterUserHandler (RFL-26).
 *
 * Les adaptateurs d'entrée lisent le motif sans connaître les exceptions du Domain : le front
 * (couche UIWeb de deptrac.yaml) ne dépend que de l'Application. L'exception du Domain reste
 * accessible par getPrevious().
 */
final class RegistrationRefused extends \RuntimeException
{
    private function __construct(
        public readonly RegistrationRefusal $reason,
        \Throwable $previous,
    ) {
        parent::__construct($previous->getMessage(), previous: $previous);
    }

    public static function invalidEmail(InvalidEmail $previous): self
    {
        return new self(RegistrationRefusal::InvalidEmail, $previous);
    }

    public static function emailAlreadyUsed(EmailAlreadyUsed $previous): self
    {
        return new self(RegistrationRefusal::EmailAlreadyUsed, $previous);
    }
}
