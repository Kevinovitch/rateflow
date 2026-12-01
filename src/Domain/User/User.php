<?php

declare(strict_types=1);

namespace App\Domain\User;

/**
 * Utilisateur de RateFlow.
 *
 * Le mot de passe arrive déjà haché (HashedPassword) : le hachage et sa vérification
 * ne relèvent pas du Domain, qui ne voit jamais le mot de passe en clair.
 *
 * Non déclarée final : Doctrine ORM génère pour chaque entité un proxy qui en hérite
 * (docs/adr/0008-doctrine-orm-mapping-xml.md). Elle n'est pas faite pour être étendue.
 *
 * @final
 */
class User
{
    private function __construct(
        private readonly UserId $id,
        private readonly Email $email,
        private readonly HashedPassword $password,
        private readonly \DateTimeImmutable $createdAt,
    ) {}

    /**
     * @param \DateTimeImmutable $at moment de l'inscription
     */
    public static function register(UserId $id, Email $email, HashedPassword $password, \DateTimeImmutable $at): self
    {
        return new self($id, $email, $password, $at);
    }

    public function id(): UserId
    {
        return $this->id;
    }

    public function email(): Email
    {
        return $this->email;
    }

    public function password(): HashedPassword
    {
        return $this->password;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
