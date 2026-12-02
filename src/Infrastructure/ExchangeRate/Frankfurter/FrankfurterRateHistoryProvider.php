<?php

declare(strict_types=1);

namespace App\Infrastructure\ExchangeRate\Frankfurter;

use App\Domain\Money\Currency;
use App\Domain\Money\Exception\ExchangeRateUnavailable;
use App\Domain\Money\Exception\InvalidExchangeRate;
use App\Domain\Money\Exception\UnsupportedCurrency;
use App\Domain\Money\ExchangeRate;
use App\Domain\Money\RateHistoryProvider;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Taux de référence de la BCE publiés par Frankfurter sur une période, via
 * GET /v2/rates?base={base}&quotes={quote}&from={Y-m-d}&to={Y-m-d}&providers=ecb (ADR 0013, ADR 0023).
 *
 * Frankfurter ne renvoie que les jours de publication de la BCE, mais ajoute en tête le dernier taux
 * publié avant « from » quand ce jour n'en a pas (un samedi, par exemple) : les taux hors de la
 * période demandée sont écartés.
 *
 * Même client que les taux du jour (frankfurter.client). Aucune exception HttpClient ne sort d'ici,
 * avec les mêmes règles que FrankfurterExchangeRateProvider : 404, 422 « invalid currency » et liste
 * vide donnent UnsupportedCurrency, tout le reste ExchangeRateUnavailable.
 */
final readonly class FrankfurterRateHistoryProvider implements RateHistoryProvider
{
    private const string DAY_FORMAT = 'Y-m-d';

    public function __construct(
        private HttpClientInterface $client,
    ) {}

    public function ratesBetween(Currency $base, Currency $quote, \DateTimeImmutable $firstDay, \DateTimeImmutable $lastDay): array
    {
        // Contrat d'ExchangeRate : pas de taux entre deux devises identiques
        if ($base->equals($quote)) {
            throw ExchangeRateUnavailable::forPair($base, $quote);
        }

        $from = $firstDay->format(self::DAY_FORMAT);
        $to = $lastDay->format(self::DAY_FORMAT);

        $rates = [];
        foreach ($this->fetch($base, $quote, $from, $to) as $response) {
            if ($response->base !== $base->code() || $response->quote !== $quote->code()) {
                throw ExchangeRateUnavailable::forPair($base, $quote, new \UnexpectedValueException(sprintf('Frankfurter answered with pair "%s/%s".', $response->base, $response->quote)));
            }

            // Comparaison de chaînes Y-m-d : comparaison de dates
            $day = $response->date->format(self::DAY_FORMAT);
            if ($day < $from || $day > $to) {
                continue;
            }

            try {
                $rates[$day] = ExchangeRate::of($base, $quote, $response->rate, $response->date);
            } catch (InvalidExchangeRate $exception) {
                // Par exemple un taux plus précis que ExchangeRate::MAX_DECIMALS (ADR 0010)
                throw ExchangeRateUnavailable::forPair($base, $quote, $exception);
            }
        }

        if ([] === $rates) {
            throw ExchangeRateUnavailable::forPair($base, $quote, new \UnexpectedValueException(sprintf('Frankfurter answered with no rate between %s and %s.', $from, $to)));
        }

        // Une date en double garde son dernier taux ; ordre chronologique garanti
        ksort($rates, \SORT_STRING);

        return array_values($rates);
    }

    /**
     * @return list<PairRateResponse>
     *
     * @throws ExchangeRateUnavailable
     */
    private function fetch(Currency $base, Currency $quote, string $from, string $to): array
    {
        try {
            $content = $this->client->request('GET', 'rates', [
                'query' => FrankfurterApi::QUERY + ['base' => $base->code(), 'quotes' => $quote->code(), 'from' => $from, 'to' => $to],
            ])->getContent();
        } catch (ClientExceptionInterface $exception) {
            if (FrankfurterApi::meansUnsupportedCurrency($exception)) {
                throw UnsupportedCurrency::forPair($base, $quote, $exception);
            }

            throw ExchangeRateUnavailable::forPair($base, $quote, $exception);
        } catch (ExceptionInterface $exception) {
            // Délai dépassé, erreur de transport, redirection, 5xx
            throw ExchangeRateUnavailable::forPair($base, $quote, $exception);
        }

        if (TimeSeriesResponse::isEmpty($content)) {
            throw UnsupportedCurrency::forPair($base, $quote, new \UnexpectedValueException('Frankfurter answered with no rate.'));
        }

        try {
            return TimeSeriesResponse::fromJson($content);
        } catch (\UnexpectedValueException $exception) {
            // Corps illisible ou incomplet
            throw ExchangeRateUnavailable::forPair($base, $quote, $exception);
        }
    }
}
