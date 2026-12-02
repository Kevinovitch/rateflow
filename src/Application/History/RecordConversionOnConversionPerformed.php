<?php

declare(strict_types=1);

namespace App\Application\History;

use App\Application\Bus\EventHandler;
use App\Application\Conversion\ConversionPerformed;
use App\Domain\Conversion\Conversion;
use App\Domain\Conversion\ConversionHistory;
use Psr\Log\LoggerInterface;

/**
 * Enregistre chaque conversion réussie dans l'historique (RFL-15), à l'écoute de ConversionPerformed.
 *
 * L'historique est secondaire : son échec ne doit jamais faire échouer la conversion, déjà calculée
 * et attendue par l'utilisateur. Toute exception est donc capturée ici et journalisée (niveau error),
 * jamais relancée vers l'event.bus ni le command.bus
 * (docs/adr/0015-historique-des-conversions-sur-evenement.md).
 *
 * Le journal ne porte ni montant ni message d'exception (qu'un pilote de base de données peut
 * accompagner de la ligne refusée) : identifiants, devises, dates et classe de l'exception suffisent
 * à diagnostiquer.
 */
final readonly class RecordConversionOnConversionPerformed implements EventHandler
{
    public function __construct(
        private ConversionHistory $history,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(ConversionPerformed $event): void
    {
        $id = null;

        try {
            $id = $this->history->nextIdentity();
            $this->history->record(Conversion::performed(
                $id,
                $event->userId,
                $event->source,
                $event->converted,
                $event->rate,
                $event->rateDate,
                $event->occurredAt,
            ));
        } catch (\Throwable $exception) {
            $this->logger->error('Conversion not recorded in the history: {exception_class}.', [
                'conversion_id' => $id?->toString(),
                'user_id' => $event->userId->toString(),
                'source_currency' => $event->source->currency()->code(),
                'target_currency' => $event->converted->currency()->code(),
                'rate_date' => $event->rateDate->format('Y-m-d'),
                'performed_at' => $event->occurredAt->format(\DATE_ATOM),
                'exception_class' => $exception::class,
            ]);
        }
    }
}
