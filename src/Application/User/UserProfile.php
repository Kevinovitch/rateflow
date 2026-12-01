<?php

declare(strict_types=1);

namespace App\Application\User;

use App\Domain\User\User;

/**
 * Vue publique d'un utilisateur : jamais l'empreinte du mot de passe.
 */
final readonly class UserProfile
{
    public function __construct(
        public string $id,
        public string $email,
    ) {}

    public static function of(User $user): self
    {
        return new self($user->id()->toString(), $user->email()->toString());
    }
}
