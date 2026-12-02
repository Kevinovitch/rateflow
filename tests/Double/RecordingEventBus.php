<?php

declare(strict_types=1);

namespace App\Tests\Double;

use App\Application\Bus\Event;
use App\Application\Bus\EventBus;

/**
 * Garde les événements publiés, dans l'ordre, sans les remettre à personne.
 */
final class RecordingEventBus implements EventBus
{
    /** @var list<Event> */
    public array $published = [];

    public function publish(Event $event): void
    {
        $this->published[] = $event;
    }
}
