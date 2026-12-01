<?php

declare(strict_types=1);

namespace App\UI\Api;

use Gesdinet\JWTRefreshTokenBundle\Event\RefreshAuthenticationFailureEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationFailureEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rend en Problem Details (RFC 7807 / 9457) les échecs d'authentification du firewall api (RFL-9),
 * au même format que App\UI\Api\ProblemDetailsExceptionListener.
 *
 * Lexik et Gesdinet répondent eux-mêmes, sans lever d'exception jusqu'au kernel : on remplace
 * leur réponse JSON ({code, message}) via leurs événements. Le statut et les en-têtes
 * (« WWW-Authenticate: Bearer ») de la réponse d'origine sont conservés.
 *
 * Le détail est fixe pour chaque cas : il ne reprend jamais le message de l'exception, qui pourrait
 * révéler si une adresse existe ou contenir le token reçu.
 */
final class AuthenticationProblemDetailsListener
{
    public const string INVALID_CREDENTIALS = 'Invalid credentials.';
    public const string TOKEN_NOT_FOUND = 'An access token is required.';
    public const string TOKEN_INVALID = 'The access token is invalid.';
    public const string TOKEN_EXPIRED = 'The access token has expired.';
    public const string REFRESH_TOKEN_INVALID = 'The refresh token is invalid or expired.';

    /**
     * Identifiants refusés à la connexion : même détail que l'adresse existe ou non.
     */
    #[AsEventListener(event: Events::AUTHENTICATION_FAILURE)]
    public function onLoginFailure(AuthenticationFailureEvent $event): void
    {
        $event->setResponse($this->problem(self::INVALID_CREDENTIALS, $event->getResponse()));
    }

    #[AsEventListener(event: Events::JWT_NOT_FOUND)]
    public function onTokenNotFound(AuthenticationFailureEvent $event): void
    {
        $event->setResponse($this->problem(self::TOKEN_NOT_FOUND, $event->getResponse()));
    }

    /**
     * Signature, format ou utilisateur du token invalides.
     */
    #[AsEventListener(event: Events::JWT_INVALID)]
    public function onTokenInvalid(AuthenticationFailureEvent $event): void
    {
        $event->setResponse($this->problem(self::TOKEN_INVALID, $event->getResponse()));
    }

    #[AsEventListener(event: Events::JWT_EXPIRED)]
    public function onTokenExpired(AuthenticationFailureEvent $event): void
    {
        $event->setResponse($this->problem(self::TOKEN_EXPIRED, $event->getResponse()));
    }

    /**
     * Refresh token absent, inconnu (dont déjà utilisé) ou expiré : un seul détail.
     */
    #[AsEventListener(event: 'gesdinet.refresh_token_failure')]
    public function onRefreshFailure(RefreshAuthenticationFailureEvent $event): void
    {
        $event->setResponse($this->problem(self::REFRESH_TOKEN_INVALID, $event->getResponse()));
    }

    private function problem(string $detail, ?Response $original): JsonResponse
    {
        $status = $original?->getStatusCode() ?? Response::HTTP_UNAUTHORIZED;

        $response = new JsonResponse(
            [
                'type' => 'about:blank',
                'title' => Response::$statusTexts[$status] ?? 'Unknown Error',
                'status' => $status,
                'detail' => $detail,
            ],
            $status,
        );
        $response->headers->set('Content-Type', ProblemDetailsExceptionListener::CONTENT_TYPE);

        $authenticate = $original?->headers->get('WWW-Authenticate');
        if (null !== $authenticate) {
            $response->headers->set('WWW-Authenticate', $authenticate);
        }

        return $response;
    }
}
