<?php

declare(strict_types=1);

namespace App\Domain\User;

use App\Domain\User\Exception\EmailAlreadyUsed;

/**
 * Ensemble des utilisateurs connus de RateFlow.
 *
 * Une adresse e-mail n'appartient qu'à un seul utilisateur.
 */
interface UserRepository
{
    /**
     * Fournit un identifiant jamais attribué, pour un utilisateur pas encore enregistré.
     */
    public function nextIdentity(): UserId;

    /**
     * Ajoute l'utilisateur, ou remplace celui qui porte le même identifiant.
     *
     * @throws EmailAlreadyUsed si un autre utilisateur a déjà cette adresse, y compris
     *                          s'il a été enregistré entre une vérification et cet appel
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

    /**
     * Comme ofEmail(), la recherche ignore la casse de la saisie.
     */
    public function existsByEmail(Email $email): bool;
}
