<?php

declare(strict_types=1);

namespace App\UI\Http\Request;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Corps de POST /api/v1/register.
 *
 * Les valeurs par défaut transforment un champ absent en violation NotBlank (422 ciblant
 * le champ) plutôt qu'en erreur de désérialisation.
 */
final readonly class RegisterRequest
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Email(normalizer: 'trim')]
        // Longueur de la colonne users.email
        #[Assert\Length(max: 180, normalizer: 'trim')]
        public string $email = '',
        #[Assert\NotBlank]
        // max : limite du composant PasswordHasher de Symfony
        #[Assert\Length(min: 8, max: 4096)]
        #[Assert\PasswordStrength]
        #[\SensitiveParameter]
        public string $password = '',
    ) {}
}
