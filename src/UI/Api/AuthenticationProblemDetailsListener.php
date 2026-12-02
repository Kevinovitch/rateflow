<?php

declare(strict_types=1);

namespace App\UI\Api;

use Gesdinet\JWTRefreshTokenBundle\Event\RefreshAuthenticationFailureEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationFailureEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;

/**
 * Rend en Problem Details (RFC 7807 / 9457) les échecs d'authentification du firewall api (RFL-9),
 * au même format que App\UI\Api\ProblemDetailsExceptionListener.
 *
 * Lexik et Gesdinet répondent eux-mêmes, sans lever d'exception jusqu'au kernel : on remplace
 * leur réponse JSON ({code, message}) via leurs événements. Le statut et les en-têtes
 * (« WWW-Authenticate: Bearer ») de la réponse d'origine sont conservés.
 *
 * Trop d'échecs de connexion (login_throttling, RFL-19, docs/adr/0017-limitation-de-debit.md) : 429
 * avec Retry-After au lieu de la 401 de Lexik.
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
    public const string TOO_MANY_LOGIN_ATTEMPTS = 'Too many failed login attempts. Retry after the delay given by the Retry-After header.';

    /**
     * Identifiants refusés à la connexion : même détail que l'adresse existe ou non.
     */
    #[AsEventListener(event: Events::AUTHENTICATION_FAILURE)]
    public function onLoginFailure(AuthenticationFailureEvent $event): void
    {
        $exception = $event->getException();

        if ($exception instanceof TooManyLoginAttemptsAuthenticationException) {
            $event->setResponse($this->tooManyLoginAttempts($exception));

            return;
        }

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

    /**
     * Le limiteur ne transmet que le délai arrondi à la minute supérieure (seuil de l'exception) :
     * Retry-After en est la valeur en secondes, jamais plus courte que l'attente réelle.
     */
    private function tooManyLoginAttempts(TooManyLoginAttemptsAuthenticationException $exception): JsonResponse
    {
        $minutes = $exception->getMessageData()['%minutes%'] ?? null;
        $retryAfter = max(1, (\is_int($minutes) ? $minutes : 0) * 60);

        $response = $this->problem(self::TOO_MANY_LOGIN_ATTEMPTS, null, Response::HTTP_TOO_MANY_REQUESTS);
        $response->headers->set('Retry-After', (string) $retryAfter);

        return $response;
    }

    private function problem(string $detail, ?Response $original, ?int $status = null): JsonResponse
    {
        $status ??= $original?->getStatusCode() ?? Response::HTTP_UNAUTHORIZED;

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
