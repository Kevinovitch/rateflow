<?php

declare(strict_types=1);

namespace App\Application\User;

use App\Application\Bus\Command;
use App\Domain\User\UserId;

/**
 * Inscription d'un nouvel utilisateur, envoyée sur le bus de commandes par l'API (POST /api/v1/register)
 * comme par le front (/inscription) : un seul cas d'usage (docs/adr/0020-deux-firewalls-session-et-jwt.md).
 *
 * Le mot de passe est en clair : il n'est transmis qu'au PasswordHasher.
 *
 * @implements Command<UserId>
 */
final readonly class RegisterUser implements Command
{
    public function __construct(
        public string $email,
        #[\SensitiveParameter]
        public string $plainPassword,
    ) {}
}
