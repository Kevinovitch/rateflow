<?php

declare(strict_types=1);

namespace App\Infrastructure\ExchangeRate\Frankfurter;

use App\Domain\Money\Currency;
use App\Domain\Money\CurrencyCatalog;
use App\Domain\Money\Exception\CurrencyCatalogUnavailable;
use App\Domain\Money\Exception\InvalidCurrency;
use App\Domain\Money\Exception\InvalidCurrencyName;
use App\Domain\Money\NamedCurrency;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Devises cotées par Frankfurter (https://frankfurter.dev), via GET /currencies, par exemple :
 * {"AUD":"Australian Dollar","BRL":"Brazilian Real",...}.
 *
 * Même client que les taux (frankfurter.client : URL de base, délais, en-tête Accept). Aucune
 * exception HttpClient ne sort d'ici : toutes deviennent CurrencyCatalogUnavailable, comme une
 * réponse illisible ou vide.
 *
 * Un code que le domaine refuse (devise retirée de la circulation ou inconnue d'ISO 4217) est
 * ignoré : on ne liste que des devises convertibles, et une seule entrée inattendue ne doit pas
 * priver l'utilisateur de toute la liste.
 */
final readonly class FrankfurterCurrencyCatalog implements CurrencyCatalog
{
    public function __construct(
        private HttpClientInterface $client,
    ) {}

    public function currencies(): array
    {
        try {
            $content = $this->client->request('GET', 'currencies')->getContent();

            return self::parse($content);
        } catch (ExceptionInterface|\UnexpectedValueException $exception) {
            // Délai dépassé, erreur de transport, redirection, 4xx/5xx, corps illisible, incomplet ou vide
            throw CurrencyCatalogUnavailable::because($exception);
        }
    }

    /**
     * @return list<NamedCurrency>
     *
     * @throws \UnexpectedValueException
     */
    private static function parse(string $json): array
    {
        try {
            $data = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \UnexpectedValueException('Frankfurter response is not valid JSON.', previous: $exception);
        }

        if (!\is_array($data) || array_is_list($data)) {
            throw new \UnexpectedValueException('Frankfurter response is not a non-empty JSON object.');
        }

        $currencies = [];
        foreach ($data as $code => $name) {
            if (!\is_string($code) || !\is_string($name)) {
                throw new \UnexpectedValueException('Frankfurter response must map currency codes to names.');
            }

            try {
                $currencies[] = NamedCurrency::of(Currency::of($code), $name);
            } catch (InvalidCurrency|InvalidCurrencyName) {
                continue;
            }
        }

        // Rien de convertible : réponse inexploitable, plutôt qu'une liste vide mise en cache pour 24 h
        if ([] === $currencies) {
            throw new \UnexpectedValueException('Frankfurter response lists no supported currency.');
        }

        return $currencies;
    }
}
