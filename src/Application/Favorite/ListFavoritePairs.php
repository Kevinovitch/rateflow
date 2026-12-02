<?php

declare(strict_types=1);

namespace App\Application\Favorite;

use App\Application\Bus\Query;

/**
 * Paires favorites de l'utilisateur authentifié (GET /api/v1/favorites, RFL-30).
 *
 * L'utilisateur est celui du token, jamais un paramètre de la requête.
 *
 * @implements Query<list<FavoritePairView>>
 */
final readonly class ListFavoritePairs implements Query
{
    /**
     * @param string $userEmail identifiant de connexion de l'utilisateur authentifié
     */
    public function __construct(
        public string $userEmail,
    ) {}
}
