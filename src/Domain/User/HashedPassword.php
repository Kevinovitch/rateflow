<?php

declare(strict_types=1);

namespace App\Domain\User;

use App\Domain\User\Exception\InvalidPasswordHash;

/**
 * Empreinte d'un mot de passe, produite par un PasswordHasher.
 *
 * Le Domain ne manipule jamais le mot de passe en clair : il ne reçoit que son empreinte,
 * conservée telle quelle, sans interprétation de son format (algorithme, coût, sel).
 */
final readonly class HashedPassword
{
    private function __construct(
        private string $value,
    ) {}

    /**
     * @throws InvalidPasswordHash si l'empreinte est vide ou ne contient que des espaces
     */
    public static function fromString(string $value): self
    {
        if ('' === trim($value)) {
            throw InvalidPasswordHash::empty();
        }

        return new self($value);
    }

    public function toString(): string
    {
        return $this->value;
    }
}
