<?php

declare(strict_types=1);

namespace App\Infrastructure\Bus;

use App\Application\Bus\Command;
use App\Application\Bus\CommandBus;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * CommandBus sur le bus Messenger command.bus, synchrone (config/packages/messenger.yaml,
 * docs/adr/0014-bus-de-commandes-et-d-evenements.md).
 *
 * Même modèle que MessengerQueryBus : HandleTrait exige exactement un handler et renvoie son
 * résultat ; l'exception du handler, enveloppée par Messenger dans HandlerFailedException, est
 * déballée pour que l'appelant reçoive l'exception métier.
 */
final class MessengerCommandBus implements CommandBus
{
    use HandleTrait;

    public function __construct(
        #[Autowire(service: 'command.bus')]
        MessageBusInterface $messageBus,
    ) {
        $this->messageBus = $messageBus;
    }

    /**
     * @template TResult
     *
     * @param Command<TResult> $command
     *
     * @return TResult
     */
    public function dispatch(Command $command): mixed
    {
        try {
            /** @var TResult $result le handler de cette commande renvoie TResult (Command<TResult>) */
            $result = $this->handle($command);
        } catch (HandlerFailedException $exception) {
            // Bus synchrone, un seul handler : une seule exception enveloppée
            throw $exception->getWrappedExceptions()[array_key_first($exception->getWrappedExceptions())] ?? $exception;
        }

        return $result;
    }
}
