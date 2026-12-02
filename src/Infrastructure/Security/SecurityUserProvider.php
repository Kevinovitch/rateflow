<?php

declare(strict_types=1);

namespace App\Infrastructure\Security;

use App\Domain\User\Email;
use App\Domain\User\Exception\InvalidEmail;
use App\Domain\User\UserRepository;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * Charge les utilisateurs des firewalls api (RFL-9) et main (RFL-26) par leur adresse e-mail, via le
 * port UserRepository.
 *
 * Utilisé à la connexion (json_login, form_login), à chaque requête authentifiée par JWT (claim
 * « username »), au refresh (« username » du refresh token) et à chaque requête du front en session
 * (refreshUser) : un utilisateur supprimé perd l'accès aussitôt.
 *
 * @implements UserProviderInterface<SecurityUser>
 */
final readonly class SecurityUserProvider implements UserProviderInterface
{
    public function __construct(
        private UserRepository $users,
    ) {}

    /**
     * @throws UserNotFoundException si l'adresse est mal formée ou inconnue ; json_login la
     *                               masque en BadCredentialsException (hide_user_not_found)
     */
    public function loadUserByIdentifier(string $identifier): SecurityUser
    {
        try {
            $user = $this->users->ofEmail(Email::fromString($identifier));
        } catch (InvalidEmail) {
            $user = null;
        }

        if (null === $user) {
            $exception = new UserNotFoundException();
            $exception->setUserIdentifier($identifier);

            throw $exception;
        }

        return new SecurityUser($user);
    }

    /**
     * Recharge l'utilisateur gardé en session par le firewall main (l'api, sans état, ne l'appelle pas).
     */
    public function refreshUser(UserInterface $user): SecurityUser
    {
        if (!$user instanceof SecurityUser) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', $user::class));
        }

        return $this->loadUserByIdentifier($user->getUserIdentifier());
    }

    public function supportsClass(string $class): bool
    {
        return SecurityUser::class === $class || is_subclass_of($class, SecurityUser::class);
    }
}
