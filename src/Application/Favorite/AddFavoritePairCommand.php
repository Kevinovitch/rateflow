<?php

declare(strict_types=1);

namespace App\Application\Favorite;

use App\Application\Bus\Command;

/**
 * Ajout d'une paire de devises aux favoris de l'utilisateur authentifié (POST /api/v1/favorites, RFL-30).
 *
 * L'utilisateur est celui du token, jamais un champ de la requête. Les codes sont ceux reçus, pas
 * encore validés : le handler les vérifie et signale chaque champ refusé (InvalidFavoritePairInput).
 *
 * @implements Command<FavoritePairView>
 */
final readonly class AddFavoritePairCommand implements Command
{
    public const string SOURCE = 'source';
    public const string TARGET = 'target';

    /**
     * @param string $userEmail identifiant de connexion de l'utilisateur authentifié
     * @param string $source    code ISO 4217 de la devise source
     * @param string $target    code ISO 4217 de la devise cible
     */
    public function __construct(
        public string $userEmail,
        public string $source,
        public string $target,
    ) {}
}
