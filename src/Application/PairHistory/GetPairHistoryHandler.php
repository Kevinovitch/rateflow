<?php

declare(strict_types=1);

namespace App\Application\PairHistory;

use App\Application\Bus\QueryHandler;
use App\Application\Clock\Clock;
use App\Domain\Money\Currency;
use App\Domain\Money\Exception\ExchangeRateUnavailable;
use App\Domain\Money\Exception\InvalidCurrency;
use App\Domain\Money\Exception\InvalidPeriod;
use App\Domain\Money\Exception\UnsupportedCurrency;
use App\Domain\Money\Period;
use App\Domain\Money\RateHistoryProvider;

/**
 * Taux publiés pour une paire sur une période qui se termine aujourd'hui (RFL-31).
 *
 * Validation, chaque refus ciblant son paramètre (InvalidPairHistoryQuery) : from et to sont des
 * codes ISO 4217 en circulation, distincts ; period est l'une des valeurs de Period.
 *
 * « Aujourd'hui » est le jour de Francfort, celui des publications de la BCE
 * (docs/adr/0011-cache-des-taux-et-repli.md) : la période se termine aujourd'hui, inclus, et
 * commence le même jour une semaine ou des mois plus tôt (Period::firstDay()).
 */
final readonly class GetPairHistoryHandler implements QueryHandler
{
    private const string PUBLICATION_TIMEZONE = 'Europe/Berlin';

    public function __construct(
        private RateHistoryProvider $provider,
        private Clock $clock,
    ) {}

    /**
     * @throws InvalidPairHistoryQuery si un paramètre est refusé
     * @throws UnsupportedCurrency     si la source ne cote pas la paire
     * @throws ExchangeRateUnavailable si aucun taux n'est disponible
     */
    public function __invoke(GetPairHistory $query): PairHistoryView
    {
        $errors = [];
        $from = self::currency($query->from, GetPairHistory::FROM, $errors);
        $to = self::currency($query->to, GetPairHistory::TO, $errors);

        if (null !== $from && null !== $to && $from->equals($to)) {
            $errors[GetPairHistory::TO] = sprintf('This value should be different from "%s" (%s).', GetPairHistory::FROM, $from->code());
        }

        try {
            $period = Period::of($query->period);
        } catch (InvalidPeriod $exception) {
            $errors[GetPairHistory::PERIOD] = $exception->getMessage();
            $period = null;
        }

        if ([] !== $errors) {
            throw InvalidPairHistoryQuery::withErrors($errors);
        }

        // Sans erreur, les trois paramètres ont été validés
        \assert(null !== $from && null !== $to && null !== $period);

        $lastDay = $this->clock->now()->setTimezone(new \DateTimeZone(self::PUBLICATION_TIMEZONE))->setTime(0, 0);
        $rates = $this->provider->ratesBetween($from, $to, $period->firstDay($lastDay), $lastDay);

        return new PairHistoryView(
            $from->code(),
            $to->code(),
            $period->value,
            array_map(DailyRateView::of(...), $rates),
        );
    }

    /**
     * @param array<string, string> $errors
     */
    private static function currency(string $code, string $field, array &$errors): ?Currency
    {
        try {
            return Currency::of($code);
        } catch (InvalidCurrency $exception) {
            $errors[$field] = $exception->getMessage();

            return null;
        }
    }
}
