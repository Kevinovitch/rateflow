<?php

declare(strict_types=1);

namespace App\UI\Api;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Limitation de débit de POST /api/v1/conversions (RFL-19, docs/adr/0017-limitation-de-debit.md) :
 * fenêtre glissante par utilisateur authentifié (limiteur limiter.conversions, compteurs dans Redis).
 *
 * Préoccupation HTTP, vérifiée avant le contrôleur : une requête refusée n'atteint ni la validation
 * du corps, ni le bus de commandes, ni ConvertCurrencyHandler ; aucun événement n'est publié. Le
 * refus est une TooManyRequestsHttpException (429 avec Retry-After), rendue en Problem Details par
 * ProblemDetailsExceptionListener.
 *
 * Toute réponse de la route, 429 comprise, porte RateLimit-Limit, RateLimit-Remaining et
 * RateLimit-Reset (secondes avant qu'une requête soit de nouveau acceptée, 0 s'il en reste).
 *
 * Priorité 0 : après le firewall (8), qui a authentifié l'utilisateur ou déjà répondu 401.
 */
final readonly class ConversionRateLimitListener
{
    public const string ROUTE = 'api_v1_conversions';
    public const string DETAIL = 'Too many conversion requests. Retry after the delay given by the Retry-After header.';

    private const string RATE_LIMIT_ATTRIBUTE = '_app_conversion_rate_limit';

    public function __construct(
        #[Autowire(service: 'limiter.conversions')]
        private RateLimiterFactoryInterface $limiter,
        private TokenStorageInterface $tokenStorage,
    ) {}

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 0)]
    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if (!$event->isMainRequest() || self::ROUTE !== $request->attributes->get('_route')) {
            return;
        }

        $user = $this->tokenStorage->getToken()?->getUser();
        // Sans utilisateur, l'access_control a déjà refusé la requête : rien à compter
        if (null === $user) {
            return;
        }

        // Clé : empreinte de l'identifiant, pour ne pas écrire l'adresse e-mail en clair dans Redis
        $limit = $this->limiter->create(hash('sha256', $user->getUserIdentifier()))->consume();
        $request->attributes->set(self::RATE_LIMIT_ATTRIBUTE, $limit);

        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, self::secondsUntil($limit)), self::DETAIL);
        }
    }

    #[AsEventListener(event: KernelEvents::RESPONSE)]
    public function onResponse(ResponseEvent $event): void
    {
        $limit = $event->getRequest()->attributes->get(self::RATE_LIMIT_ATTRIBUTE);

        if (!$event->isMainRequest() || !$limit instanceof RateLimit) {
            return;
        }

        self::addHeaders($event->getResponse(), $limit);
    }

    private static function addHeaders(Response $response, RateLimit $limit): void
    {
        $response->headers->set('RateLimit-Limit', (string) $limit->getLimit());
        $response->headers->set('RateLimit-Remaining', (string) $limit->getRemainingTokens());
        $response->headers->set('RateLimit-Reset', (string) self::secondsUntil($limit));
    }

    private static function secondsUntil(RateLimit $limit): int
    {
        return max(0, $limit->getRetryAfter()->getTimestamp() - time());
    }
}
