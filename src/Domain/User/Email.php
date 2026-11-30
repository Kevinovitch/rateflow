<?php

declare(strict_types=1);

namespace App\Domain\User;

use App\Domain\User\Exception\InvalidEmail;

/**
 * Adresse e-mail normalisée : espaces de bord retirés, tout en minuscules.
 *
 * Contrairement à Currency, on normalise ici : la casse d'une adresse saisie ne doit pas
 * permettre de créer deux comptes pour la même boîte. La partie locale est en théorie sensible
 * à la casse (RFC 5321), mais aucun fournisseur courant ne l'exploite.
 */
final readonly class Email
{
    private function __construct(
        private string $value,
    ) {}

    /**
     * @throws InvalidEmail
     */
    public static function fromString(string $value): self
    {
        $normalized = strtolower(trim($value));

        if (false === filter_var($normalized, \FILTER_VALIDATE_EMAIL)) {
            throw InvalidEmail::malformed($value);
        }

        return new self($normalized);
    }

    public function toString(): string
    {
        return $this->value;
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
