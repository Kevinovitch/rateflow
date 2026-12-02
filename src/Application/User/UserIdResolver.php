<?php

declare(strict_types=1);

namespace App\Application\User;

use App\Domain\User\Email;
use App\Domain\User\Exception\InvalidEmail;
use App\Domain\User\UserId;
use App\Domain\User\UserRepository;

/**
 * Identifiant de l'utilisateur authentifié, à partir de son identifiant de connexion (l'adresse e-mail).
 *
 * Partagé par les cas d'usage qui agissent pour l'utilisateur connecté : conversion (RFL-14) et
 * historique (RFL-16). L'appelant fournit l'adresse tirée du token ; l'Application ignore comment
 * l'utilisateur a été authentifié.
 */
final readonly class UserIdResolver
{
    public function __construct(
        private UserRepository $users,
    ) {}

    /**
     * @throws UnknownUser si aucun utilisateur n'a cette adresse (supprimé depuis son authentification), ou si elle est mal formée
     */
    public function ofEmail(string $email): UserId
    {
        try {
            $user = $this->users->ofEmail(Email::fromString($email));
        } catch (InvalidEmail) {
            $user = null;
        }

        return $user?->id() ?? throw UnknownUser::withEmail($email);
    }
}
