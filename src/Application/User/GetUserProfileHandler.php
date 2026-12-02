<?php

declare(strict_types=1);

namespace App\Application\User;

use App\Application\Bus\QueryHandler;
use App\Domain\User\Email;
use App\Domain\User\Exception\InvalidEmail;
use App\Domain\User\UserRepository;

/**
 * Lit le profil d'un utilisateur (GET /api/v1/me, RFL-9).
 *
 * L'appelant fournit l'adresse de l'utilisateur authentifié : l'Application ignore
 * comment il a été authentifié.
 */
final readonly class GetUserProfileHandler implements QueryHandler
{
    public function __construct(
        private UserRepository $users,
    ) {}

    /**
     * @return UserProfile|null null si aucun utilisateur n'a cette adresse, ou si elle est mal formée
     */
    public function __invoke(GetUserProfile $query): ?UserProfile
    {
        try {
            $user = $this->users->ofEmail(Email::fromString($query->email));
        } catch (InvalidEmail) {
            return null;
        }

        return null === $user ? null : UserProfile::of($user);
    }
}
