<?php

declare(strict_types=1);

namespace App\Infrastructure\Clock;

use App\Application\Clock\Clock;

/**
 * Heure du système, en UTC.
 */
final readonly class SystemClock implements Clock
{
    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
