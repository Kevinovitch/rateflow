<?php

declare(strict_types=1);

namespace App\Infrastructure\Logging;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Corrélation des requêtes HTTP (RFL-24, docs/adr/0019-journaux-json-et-correlation.md).
 *
 * Au début de la requête principale : reprend l'en-tête X-Request-Id reçu s'il est valide, sinon génère
 * un UUID (RequestId). Priorité 4096 : avant tout autre écouteur, donc avant la première ligne de journal
 * de la requête (routage, firewall).
 *
 * Sur la réponse : renvoie l'identifiant dans X-Request-Id, quelle que soit la réponse (réussite,
 * Problem Details d'une exception, refus du firewall). Priorité -4096 : après les autres écouteurs, qui
 * ne peuvent plus le retirer.
 */
final readonly class RequestIdListener
{
    public function __construct(
        private RequestId $requestId,
    ) {}

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 4096)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $this->requestId->start($event->getRequest()->headers->get(RequestId::HEADER));
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -4096)]
    public function onResponse(ResponseEvent $event): void
    {
        $requestId = $this->requestId->current();

        if (!$event->isMainRequest() || null === $requestId) {
            return;
        }

        $event->getResponse()->headers->set(RequestId::HEADER, $requestId);
    }
}
