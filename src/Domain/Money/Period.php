<?php

declare(strict_types=1);

namespace App\Domain\Money;

use App\Domain\Money\Exception\InvalidPeriod;

/**
 * Durée de l'évolution d'une paire (RFL-31) : liste fermée, toute autre valeur est refusée.
 *
 * Une période se termine un jour donné (le dernier jour, inclus) et commence le même jour une
 * semaine, un, trois ou douze mois plus tôt (le premier jour, inclus). Un mois plus court ramène le
 * jour à son dernier jour : un mois avant le 31 mars est le 28 (ou 29) février, jamais le 3 mars.
 */
enum Period: string
{
    case OneWeek = '1W';
    case OneMonth = '1M';
    case ThreeMonths = '3M';
    case OneYear = '1Y';

    /**
     * @throws InvalidPeriod
     */
    public static function of(string $value): self
    {
        return self::tryFrom($value) ?? throw InvalidPeriod::unsupported($value, self::values());
    }

    /**
     * @return non-empty-list<string> les valeurs acceptées, de la plus courte à la plus longue
     */
    public static function values(): array
    {
        return array_map(static fn(self $period): string => $period->value, self::cases());
    }

    /**
     * Premier jour de la période qui se termine le jour donné, à minuit dans le fuseau de ce jour.
     */
    public function firstDay(\DateTimeImmutable $lastDay): \DateTimeImmutable
    {
        $day = $lastDay->setTime(0, 0);

        return match ($this) {
            self::OneWeek => $day->modify('-7 days'),
            self::OneMonth => self::monthsBefore($day, 1),
            self::ThreeMonths => self::monthsBefore($day, 3),
            self::OneYear => self::monthsBefore($day, 12),
        };
    }

    private static function monthsBefore(\DateTimeImmutable $day, int $months): \DateTimeImmutable
    {
        // « -1 month » seul déborderait sur le mois suivant (31 mars - 1 mois = 3 mars)
        $month = $day->modify('first day of this month')->modify(sprintf('-%d months', $months));
        $dayOfMonth = min((int) $day->format('j'), (int) $month->format('t'));

        return $month->setDate((int) $month->format('Y'), (int) $month->format('n'), $dayOfMonth);
    }
}
