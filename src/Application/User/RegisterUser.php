<?php

declare(strict_types=1);

namespace App\Application\User;

/**
 * Inscription d'un nouvel utilisateur.
 *
 * Le mot de passe est en clair : il n'est transmis qu'au PasswordHasher.
 */
final readonly class RegisterUser
{
    public function __construct(
        public string $email,
        #[\SensitiveParameter]
        public string $plainPassword,
    ) {}
}
