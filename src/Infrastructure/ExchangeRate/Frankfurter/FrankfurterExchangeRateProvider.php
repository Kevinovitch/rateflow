<?php

declare(strict_types=1);

namespace App\Infrastructure\ExchangeRate\Frankfurter;

use App\Domain\Money\Currency;
use App\Domain\Money\Exception\ExchangeRateUnavailable;
use App\Domain\Money\Exception\InvalidExchangeRate;
use App\Domain\Money\Exception\UnsupportedCurrency;
use App\Domain\Money\ExchangeRate;
use App\Domain\Money\ExchangeRateProvider;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Taux de référence de la BCE publiés par Frankfurter (https://frankfurter.dev), via
 * GET /v2/rate/{base}/{quote}?providers=ecb (ADR 0013).
 *
 * Le client reçu (frankfurter.client, config/packages/framework.yaml) porte l'URL de base,
 * les délais et l'en-tête Accept. Aucune exception HttpClient ne sort d'ici : toutes deviennent
 * ExchangeRateUnavailable, ou UnsupportedCurrency quand Frankfurter ne cote pas la paire.
 */
final readonly class FrankfurterExchangeRateProvider implements ExchangeRateProvider
{
    public function __construct(
        private HttpClientInterface $client,
    ) {}

    public function rateFor(Currency $base, Currency $quote): ExchangeRate
    {
        // Contrat du port : pas de taux entre deux devises identiques (la v2 répondrait 1.0)
        if ($base->equals($quote)) {
            throw ExchangeRateUnavailable::forPair($base, $quote);
        }

        $response = $this->fetch($base, $quote);

        if ($response->base !== $base->code() || $response->quote !== $quote->code()) {
            throw ExchangeRateUnavailable::forPair($base, $quote, new \UnexpectedValueException(sprintf('Frankfurter answered with pair "%s/%s".', $response->base, $response->quote)));
        }

        try {
            return ExchangeRate::of($base, $quote, $response->rate, $response->date);
        } catch (InvalidExchangeRate $exception) {
            // Par exemple un taux plus précis que ExchangeRate::MAX_DECIMALS (12 décimales, ADR 0010)
            throw ExchangeRateUnavailable::forPair($base, $quote, $exception);
        }
    }

    /**
     * @throws ExchangeRateUnavailable
     */
    private function fetch(Currency $base, Currency $quote): PairRateResponse
    {
        try {
            $content = $this->client->request('GET', sprintf('rate/%s/%s', $base->code(), $quote->code()), [
                'query' => FrankfurterApi::QUERY,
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

        if (PairRateResponse::isEmpty($content)) {
            throw UnsupportedCurrency::forPair($base, $quote, new \UnexpectedValueException('Frankfurter answered with no rate.'));
        }

        try {
            return PairRateResponse::fromJson($content);
        } catch (\UnexpectedValueException $exception) {
            // Corps illisible ou incomplet
            throw ExchangeRateUnavailable::forPair($base, $quote, $exception);
        }
    }
}
