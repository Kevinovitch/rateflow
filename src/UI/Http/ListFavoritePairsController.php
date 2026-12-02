<?php

declare(strict_types=1);

namespace App\UI\Http;

use App\Application\Bus\QueryBus;
use App\Application\Favorite\FavoritePairView;
use App\Application\Favorite\ListFavoritePairs;
use App\Application\User\UnknownUser;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Paires favorites de l'utilisateur authentifié, et les siennes seulement (RFL-30) : envoie
 * ListFavoritePairs sur le bus de queries.
 *
 * Tableau JSON de paires { source, target }, vide s'il n'en a aucune. Protégée par l'access_control
 * de /api/v1 (config/packages/security.yaml) : 401 sans token.
 */
final readonly class ListFavoritePairsController
{
    public function __construct(
        private QueryBus $queryBus,
    ) {}

    #[Route('/api/v1/favorites', name: 'api_v1_favorites_get', methods: ['GET'], format: 'json')]
    public function __invoke(#[CurrentUser] UserInterface $user): JsonResponse
    {
        try {
            $pairs = $this->queryBus->ask(new ListFavoritePairs($user->getUserIdentifier()));
        } catch (UnknownUser) {
            // Utilisateur supprimé entre le chargement par le firewall et cette lecture
            throw new UnauthorizedHttpException('Bearer', 'The authenticated user no longer exists.');
        }

        $response = new JsonResponse(array_map(
            static fn(FavoritePairView $pair): array => ['source' => $pair->source, 'target' => $pair->target],
            $pairs,
        ));
        // Donnée personnelle : ni cache partagé ni cache du navigateur
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
