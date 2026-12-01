<?php

declare(strict_types=1);

namespace App\Application\User;

use App\Application\Clock\Clock;
use App\Domain\User\Email;
use App\Domain\User\Exception\EmailAlreadyUsed;
use App\Domain\User\Exception\InvalidEmail;
use App\Domain\User\PasswordHasher;
use App\Domain\User\User;
use App\Domain\User\UserId;
use App\Domain\User\UserRepository;

/**
 * Inscrit un utilisateur : adresse libre, mot de passe haché, puis enregistrement.
 *
 * Service applicatif appelé directement, sans bus de commandes : l'application n'en a pas,
 * et l'inscription est synchrone (l'appelant attend l'identifiant créé).
 */
final readonly class RegisterUserHandler
{
    public function __construct(
        private UserRepository $users,
        private PasswordHasher $passwordHasher,
        private Clock $clock,
    ) {}

    /**
     * @throws InvalidEmail     si l'adresse est mal formée
     * @throws EmailAlreadyUsed si un utilisateur a déjà cette adresse
     */
    public function __invoke(RegisterUser $command): UserId
    {
        $email = Email::fromString($command->email);

        // Vérification préalable : évite de hacher (coûteux) pour rien. La contrainte d'unicité
        // du dépôt reste la garantie en cas d'inscriptions simultanées (save() lève alors EmailAlreadyUsed).
        if ($this->users->existsByEmail($email)) {
            throw EmailAlreadyUsed::byAnotherUser($email);
        }

        $user = User::register(
            $this->users->nextIdentity(),
            $email,
            $this->passwordHasher->hash($command->plainPassword),
            $this->clock->now(),
        );
        $this->users->save($user);

        return $user->id();
    }
}
