<?php

declare(strict_types=1);

namespace App\Domain\User;

use App\Domain\User\Exception\InvalidPasswordHash;

/**
 * Utilisateur de RateFlow.
 *
 * Le mot de passe arrive déjà haché : le hachage et sa vérification ne relèvent pas du Domain.
 * Le hash est conservé tel quel, sans interprétation de son format.
 */
final class User
{
    private function __construct(
        private readonly UserId $id,
        private readonly Email $email,
        private readonly string $passwordHash,
    ) {}

    /**
     * @throws InvalidPasswordHash si le hash est vide ou ne contient que des espaces
     */
    public static function register(UserId $id, Email $email, string $passwordHash): self
    {
        if ('' === trim($passwordHash)) {
            throw InvalidPasswordHash::empty();
        }

        return new self($id, $email, $passwordHash);
    }

    public function id(): UserId
    {
        return $this->id;
    }

    public function email(): Email
    {
        return $this->email;
    }

    public function passwordHash(): string
    {
        return $this->passwordHash;
    }
}
