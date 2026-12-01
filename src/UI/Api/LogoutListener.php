<?php

declare(strict_types=1);

namespace App\UI\Api;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Déconnexion du firewall api (RFL-10, docs/adr/0009-jwt-sans-etat-refresh-token.md) :
 * POST /api/v1/logout avec {"refresh_token": "..."} et un access token valide.
 *
 * L'invalidation elle-même revient à l'écouteur de Gesdinet (priorité 0), qui supprime le
 * refresh token reçu (recherché par son empreinte, hash_tokens). Cet écouteur l'encadre :
 *
 * - avant (priorité 128) : exige un access token. Symfony traite le logout avant access_control
 *   (LogoutListener -127, AccessListener -255) et Gesdinet accepte un refresh token seul ; sans
 *   cette vérification, la règle IS_AUTHENTICATED_FULLY ne s'appliquerait pas à cette route.
 *   Le refus passe par le point d'entrée jwt : même 401 Problem Details que les autres routes.
 * - après (priorité -128) : remplace la réponse JSON de Gesdinet ({code, message}) par
 *   204 No Content, que le token ait été supprimé, soit inconnu, déjà invalidé ou à un autre
 *   utilisateur (idempotent, sans révéler son existence), ou par une 400 Problem Details si le
 *   corps ne contient pas de refresh_token.
 */
final readonly class LogoutListener
{
    public const string REFRESH_TOKEN_MISSING = 'A refresh token is required.';

    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {}

    #[AsEventListener(event: LogoutEvent::class, priority: 128, dispatcher: 'security.event_dispatcher.api')]
    public function requireAccessToken(LogoutEvent $event): void
    {
        if (!$this->authorizationChecker->isGranted('IS_AUTHENTICATED_FULLY')) {
            throw new AccessDeniedException('An access token is required to log out.');
        }
    }

    #[AsEventListener(event: LogoutEvent::class, priority: -128, dispatcher: 'security.event_dispatcher.api')]
    public function respond(LogoutEvent $event): void
    {
        if (Response::HTTP_BAD_REQUEST === $event->getResponse()?->getStatusCode()) {
            $event->setResponse($this->missingRefreshToken());

            return;
        }

        $event->setResponse(new Response(status: Response::HTTP_NO_CONTENT));
    }

    private function missingRefreshToken(): JsonResponse
    {
        $response = new JsonResponse(
            [
                'type' => 'about:blank',
                'title' => Response::$statusTexts[Response::HTTP_BAD_REQUEST],
                'status' => Response::HTTP_BAD_REQUEST,
                'detail' => self::REFRESH_TOKEN_MISSING,
            ],
            Response::HTTP_BAD_REQUEST,
        );
        $response->headers->set('Content-Type', ProblemDetailsExceptionListener::CONTENT_TYPE);

        return $response;
    }
}
