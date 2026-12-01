<?php

declare(strict_types=1);

namespace App\Infrastructure\Bus;

use App\Application\Bus\Query;
use App\Application\Bus\QueryBus;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * QueryBus sur le bus Messenger query.bus, synchrone (config/packages/messenger.yaml,
 * docs/adr/0012-messenger-bus-de-queries.md).
 *
 * HandleTrait exige exactement un handler et renvoie son résultat. Messenger enveloppe toute
 * exception du handler dans HandlerFailedException : elle est déballée ici, pour que l'appelant
 * reçoive l'exception métier (traduite en statut HTTP par exception_to_status).
 */
final class MessengerQueryBus implements QueryBus
{
    use HandleTrait;

    public function __construct(
        #[Autowire(service: 'query.bus')]
        MessageBusInterface $messageBus,
    ) {
        $this->messageBus = $messageBus;
    }

    /**
     * @template TResult
     *
     * @param Query<TResult> $query
     *
     * @return TResult
     */
    public function ask(Query $query): mixed
    {
        try {
            /** @var TResult $result le handler de cette query renvoie TResult (Query<TResult>) */
            $result = $this->handle($query);
        } catch (HandlerFailedException $exception) {
            // Bus synchrone, un seul handler : une seule exception enveloppée
            throw $exception->getWrappedExceptions()[array_key_first($exception->getWrappedExceptions())] ?? $exception;
        }

        return $result;
    }
}
