<?php

declare(strict_types=1);

namespace App\Application\Favorite;

use App\Application\Bus\QueryHandler;
use App\Application\User\UnknownUser;
use App\Application\User\UserIdResolver;
use App\Domain\Favorite\FavoritePairRepository;

/**
 * Lit les paires favorites de l'utilisateur authentifié, et les siennes seulement (RFL-30), triées
 * par code de la devise source puis de la devise cible.
 */
final readonly class ListFavoritePairsHandler implements QueryHandler
{
    public function __construct(
        private FavoritePairRepository $favorites,
        private UserIdResolver $userIds,
    ) {}

    /**
     * @return list<FavoritePairView>
     *
     * @throws UnknownUser si l'utilisateur n'existe plus
     */
    public function __invoke(ListFavoritePairs $query): array
    {
        return array_map(
            FavoritePairView::of(...),
            $this->favorites->ofUser($this->userIds->ofEmail($query->userEmail)),
        );
    }
}
