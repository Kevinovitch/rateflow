<?php

declare(strict_types=1);

namespace App\Infrastructure\Bus;

use App\Application\Bus\Event;
use App\Application\Bus\EventBus;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * EventBus sur le bus Messenger event.bus, synchrone (config/packages/messenger.yaml,
 * docs/adr/0014-bus-de-commandes-et-d-evenements.md).
 *
 * Le bus accepte un événement sans écouteur (allow_no_handlers). Messenger appelle tous les
 * écouteurs, puis enveloppe leurs exceptions dans HandlerFailedException : la première est relancée
 * telle quelle, comme pour les bus de queries et de commandes.
 */
final readonly class MessengerEventBus implements EventBus
{
    public function __construct(
        #[Autowire(service: 'event.bus')]
        private MessageBusInterface $messageBus,
    ) {}

    public function publish(Event $event): void
    {
        try {
            $this->messageBus->dispatch($event);
        } catch (HandlerFailedException $exception) {
            throw $exception->getWrappedExceptions()[array_key_first($exception->getWrappedExceptions())] ?? $exception;
        }
    }
}
