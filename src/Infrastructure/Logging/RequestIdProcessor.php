<?php

declare(strict_types=1);

namespace App\Infrastructure\Logging;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Ajoute l'identifiant de corrélation (extra.request_id) à chaque ligne de journal écrite pendant une
 * requête HTTP, quels que soient le canal et le gestionnaire (RFL-24, docs/adr/0019-journaux-json-et-correlation.md).
 * Hors requête (commandes), la ligne reste sans request_id.
 */
#[AsMonologProcessor]
final readonly class RequestIdProcessor implements ProcessorInterface
{
    public function __construct(
        private RequestId $requestId,
    ) {}

    public function __invoke(LogRecord $record): LogRecord
    {
        $requestId = $this->requestId->current();

        if (null !== $requestId) {
            $record->extra['request_id'] = $requestId;
        }

        return $record;
    }
}
