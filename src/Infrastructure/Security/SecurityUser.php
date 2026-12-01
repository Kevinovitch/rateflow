<?php

declare(strict_types=1);

namespace App\Infrastructure\Security;

use App\Domain\User\User;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Adaptateur du User du Domain pour Symfony Security (RFL-9).
 *
 * Le Domain ne connaît pas Symfony Security (deptrac.yaml) : cette enveloppe lui prête
 * les interfaces attendues par le firewall, sans rien ajouter à l'entité.
 * L'identifiant de connexion est l'adresse e-mail normalisée.
 */
final readonly class SecurityUser implements UserInterface, PasswordAuthenticatedUserInterface
{
    public const string ROLE_USER = 'ROLE_USER';

    public function __construct(
        private User $user,
    ) {}

    public function user(): User
    {
        return $this->user;
    }

    /**
     * @return non-empty-string
     */
    public function getUserIdentifier(): string
    {
        $email = $this->user->email()->toString();
        \assert('' !== $email);

        return $email;
    }

    /**
     * Aucun rôle métier pour l'instant : tout utilisateur authentifié a ROLE_USER.
     *
     * @return list<string>
     */
    public function getRoles(): array
    {
        return [self::ROLE_USER];
    }

    public function getPassword(): string
    {
        return $this->user->password()->toString();
    }

    /**
     * Rien à effacer : l'objet ne contient jamais le mot de passe en clair.
     */
    #[\Deprecated]
    public function eraseCredentials(): void {}
}
