<?php

declare(strict_types=1);

namespace App\Application\User;

use App\Application\Bus\CommandHandler;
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
 * Handler du bus de commandes (docs/adr/0014-bus-de-commandes-et-d-evenements.md), partagé par l'API
 * et le front (RFL-26) ; synchrone, l'appelant reçoit l'identifiant créé.
 */
final readonly class RegisterUserHandler implements CommandHandler
{
    public function __construct(
        private UserRepository $users,
        private PasswordHasher $passwordHasher,
        private Clock $clock,
    ) {}

    /**
     * @throws RegistrationRefused si l'adresse est mal formée ou déjà utilisée
     */
    public function __invoke(RegisterUser $command): UserId
    {
        try {
            $email = Email::fromString($command->email);
        } catch (InvalidEmail $exception) {
            throw RegistrationRefused::invalidEmail($exception);
        }

        try {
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
        } catch (EmailAlreadyUsed $exception) {
            throw RegistrationRefused::emailAlreadyUsed($exception);
        }

        return $user->id();
    }
}
