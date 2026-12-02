<?php

declare(strict_types=1);

namespace App\Domain\Favorite;

use App\Domain\Favorite\Exception\FavoritePairAlreadyAdded;
use App\Domain\User\UserId;

/**
 * Paires de devises favorites des utilisateurs (RFL-30).
 *
 * Un utilisateur n'a qu'une fois la même paire (source, cible) en favori.
 */
interface FavoritePairRepository
{
    /**
     * Fournit un identifiant jamais attribué, pour une paire pas encore ajoutée.
     */
    public function nextIdentity(): FavoritePairId;

    /**
     * Ajoute la paire aux favoris de son utilisateur.
     *
     * @throws FavoritePairAlreadyAdded si l'utilisateur a déjà cette paire en favori, y compris
     *                                  si elle a été ajoutée par une requête simultanée
     */
    public function add(FavoritePair $pair): void;

    /**
     * @return list<FavoritePair> les paires de cet utilisateur seulement, triées par code de la
     *                            devise source puis de la devise cible ; vide s'il n'en a aucune
     */
    public function ofUser(UserId $userId): array;
}
