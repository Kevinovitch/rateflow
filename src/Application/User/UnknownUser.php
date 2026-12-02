<?php

declare(strict_types=1);

namespace App\Application\User;

/**
 * Aucun utilisateur n'a cet identifiant de connexion : par exemple supprimé depuis son authentification.
 */
final class UnknownUser extends \RuntimeException
{
    public static function withEmail(string $email): self
    {
        return new self(sprintf('No user has the email address "%s".', $email));
    }
}
