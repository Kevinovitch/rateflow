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
use Symfony\Contracts\HttpClient\ResponseInterface;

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
            if (self::meansUnsupportedCurrency($exception)) {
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

    /**
     * La v2 répond 404 {"status":404,"message":"not found"} pour une devise que la BCE ne cote pas
     * (KWD, ou RUB qu'elle ne publie plus), et 422 {"status":422,"message":"invalid currency: CHE"}
     * pour un code qu'elle ne connaît pas. Toute autre erreur 4xx rend le taux indisponible.
     */
    private static function meansUnsupportedCurrency(ClientExceptionInterface $exception): bool
    {
        $response = $exception->getResponse();

        return match ($response->getStatusCode()) {
            404 => true,
            422 => str_starts_with(self::message($response), 'invalid currency'),
            default => false,
        };
    }

    /**
     * Champ « message » du corps d'erreur, ou chaîne vide s'il est illisible.
     */
    private static function message(ResponseInterface $response): string
    {
        try {
            $data = json_decode($response->getContent(false), true, flags: \JSON_THROW_ON_ERROR);
        } catch (ExceptionInterface|\JsonException) {
            // Corps coupé en cours de lecture, ou qui n'est pas du JSON
            return '';
        }

        return \is_array($data) && \is_string($data['message'] ?? null) ? $data['message'] : '';
    }
}
