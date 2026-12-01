<?php

declare(strict_types=1);

namespace App\Domain\User;

/**
 * Calcule l'empreinte d'un mot de passe.
 *
 * Le mot de passe en clair ne fait que traverser ce port : il n'est ni conservé
 * ni transmis au reste du Domain, qui ne connaît que le HashedPassword obtenu.
 */
interface PasswordHasher
{
    /**
     * Deux appels avec le même mot de passe peuvent donner des empreintes différentes (sel aléatoire).
     */
    public function hash(string $plainPassword): HashedPassword;
}
