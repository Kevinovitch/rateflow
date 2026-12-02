<?php

declare(strict_types=1);

namespace App\Application\User;

use App\Application\Bus\Query;

/**
 * Profil d'un utilisateur, désigné par son adresse e-mail (l'identifiant de connexion).
 *
 * @implements Query<UserProfile|null>
 */
final readonly class GetUserProfile implements Query
{
    public function __construct(
        public string $email,
    ) {}
}
