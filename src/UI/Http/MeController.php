<?php

declare(strict_types=1);

namespace App\UI\Http;

use App\Application\Bus\QueryBus;
use App\Application\User\GetUserProfile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Utilisateur authentifié (RFL-9) : son identifiant et son adresse, jamais l'empreinte du mot de passe.
 *
 * Protégée par l'access_control de /api/v1 (config/packages/security.yaml) : sans token valide,
 * le firewall répond 401 avant d'atteindre ce contrôleur. Le profil est lu en envoyant GetUserProfile
 * sur le bus de queries (docs/adr/0012-messenger-bus-de-queries.md).
 */
final readonly class MeController
{
    public function __construct(
        private QueryBus $queryBus,
    ) {}

    #[Route('/api/v1/me', name: 'api_v1_me', methods: ['GET'], format: 'json')]
    public function __invoke(#[CurrentUser] UserInterface $user): JsonResponse
    {
        $profile = $this->queryBus->ask(new GetUserProfile($user->getUserIdentifier()));

        // Utilisateur supprimé entre le chargement par le firewall et cette lecture
        if (null === $profile) {
            throw new UnauthorizedHttpException('Bearer', 'The authenticated user no longer exists.');
        }

        $response = new JsonResponse(['id' => $profile->id, 'email' => $profile->email]);
        // Donnée personnelle : ni cache partagé ni cache du navigateur
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
