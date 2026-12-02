<?php

declare(strict_types=1);

namespace App\Application\Conversion;

use App\Application\Bus\Event;
use App\Domain\Money\Money;
use App\Domain\User\UserId;

/**
 * Une conversion a réussi (RFL-14). Publié sur le bus d'événements, une fois par conversion réussie,
 * jamais en cas d'échec ; l'historique (RFL-15) l'écoutera, la conversion l'ignore.
 */
final readonly class ConversionPerformed implements Event
{
    /**
     * @param string             $rate       taux appliqué, tel que publié ; « 1 » entre deux devises identiques
     * @param \DateTimeImmutable $rateDate   date du taux
     * @param \DateTimeImmutable $occurredAt instant de la conversion (Clock), distinct de la date du taux
     */
    public function __construct(
        public UserId $userId,
        public Money $source,
        public Money $converted,
        public string $rate,
        public \DateTimeImmutable $rateDate,
        public \DateTimeImmutable $occurredAt,
    ) {}
}
