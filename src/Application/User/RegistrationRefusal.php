<?php

declare(strict_types=1);

namespace App\Application\User;

/**
 * Motif du refus d'une inscription (RegistrationRefused).
 */
enum RegistrationRefusal
{
    /** Adresse mal formée selon le Domain */
    case InvalidEmail;

    /** Adresse déjà utilisée par un autre utilisateur */
    case EmailAlreadyUsed;
}
