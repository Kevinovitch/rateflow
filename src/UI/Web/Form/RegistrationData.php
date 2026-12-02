<?php

declare(strict_types=1);

namespace App\UI\Web\Form;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Données du formulaire d'inscription du front (RFL-26).
 *
 * Mêmes contraintes de saisie que le corps de POST /api/v1/register (App\UI\Http\Request\RegisterRequest) :
 * chaque adaptateur d'entrée vérifie la forme de ce qu'il reçoit, deptrac interdisant au front de
 * dépendre de l'API. Les règles métier (adresse valide pour le Domain, unicité) restent dans le cas
 * d'usage partagé, RegisterUser (docs/adr/0020-deux-firewalls-session-et-jwt.md).
 */
final class RegistrationData
{
    #[Assert\NotBlank(normalizer: 'trim')]
    #[Assert\Email(normalizer: 'trim')]
    // Longueur de la colonne users.email
    #[Assert\Length(max: 180, normalizer: 'trim')]
    public string $email = '';

    #[Assert\NotBlank]
    // max : limite du composant PasswordHasher de Symfony
    #[Assert\Length(min: 8, max: 4096)]
    #[Assert\PasswordStrength]
    public string $password = '';
}
