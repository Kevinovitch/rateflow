<?php

declare(strict_types=1);

namespace App\Domain\User;

/**
 * Ensemble des utilisateurs connus de RateFlow.
 */
interface UserRepository
{
    /**
     * Fournit un identifiant jamais attribué, pour un utilisateur pas encore enregistré.
     */
    public function nextIdentity(): UserId;

    /**
     * Ajoute l'utilisateur, ou remplace celui qui porte le même identifiant.
     */
    public function save(User $user): void;

    /**
     * @return User|null null si aucun utilisateur ne porte cet identifiant
     */
    public function ofId(UserId $id): ?User;

    /**
     * L'adresse étant normalisée par Email, la recherche ignore la casse de la saisie.
     *
     * @return User|null null si aucun utilisateur n'a cette adresse
     */
    public function ofEmail(Email $email): ?User;
}
