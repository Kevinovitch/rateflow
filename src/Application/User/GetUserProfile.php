<?php

declare(strict_types=1);

namespace App\Application\User;

/**
 * Profil d'un utilisateur, désigné par son adresse e-mail (l'identifiant de connexion).
 */
final readonly class GetUserProfile
{
    public function __construct(
        public string $email,
    ) {}
}
