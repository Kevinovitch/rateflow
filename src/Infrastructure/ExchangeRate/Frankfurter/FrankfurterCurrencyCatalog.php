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
 * Devises cotées par la BCE selon Frankfurter (https://frankfurter.dev), via
 * GET /v2/currencies?providers=ecb (ADR 0013), par exemple :
 * [{"iso_code":"AUD","iso_numeric":"036","name":"Australian Dollar","symbol":"$","type":"currency",
 *   "start_date":"1999-01-04","end_date":"2026-12-01"},...].
 *
 * La v2 liste aussi les devises que la BCE ne publie plus (CYP, EEK, RUB...), avec la date de leur
 * dernier taux. Ne sont gardées que les entrées de type « currency » dont end_date est la plus
 * grande de la liste : la date de la dernière publication BCE, et non la date du jour, qui
 * écarterait tout le week-end.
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
            $content = $this->client->request('GET', 'currencies', ['query' => FrankfurterApi::QUERY])->getContent();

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
        $entries = self::entries($json);
        $latest = max(array_map(static fn(array $entry): string => $entry['end_date'], $entries));

        $currencies = [];
        foreach ($entries as $entry) {
            if ('currency' !== $entry['type'] || $latest !== $entry['end_date']) {
                continue;
            }

            try {
                $currencies[] = NamedCurrency::of(Currency::of($entry['iso_code']), $entry['name']);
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

    /**
     * @return non-empty-list<array{iso_code: string, name: string, type: string, end_date: string}>
     *
     * @throws \UnexpectedValueException
     */
    private static function entries(string $json): array
    {
        try {
            $data = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \UnexpectedValueException('Frankfurter response is not valid JSON.', previous: $exception);
        }

        if (!\is_array($data) || [] === $data || !array_is_list($data)) {
            throw new \UnexpectedValueException('Frankfurter response is not a non-empty JSON array.');
        }

        $entries = [];
        foreach ($data as $entry) {
            $code = \is_array($entry) ? $entry['iso_code'] ?? null : null;
            $name = \is_array($entry) ? $entry['name'] ?? null : null;
            $type = \is_array($entry) ? $entry['type'] ?? null : null;

            if (!\is_array($entry) || !\is_string($code) || !\is_string($name) || !\is_string($type)) {
                throw new \UnexpectedValueException('Frankfurter response entries must have a string "iso_code", "name" and "type".');
            }

            $entries[] = [
                'iso_code' => $code,
                'name' => $name,
                'type' => $type,
                // Validée pour que la comparaison de chaînes « Y-m-d » soit une comparaison de dates
                'end_date' => FrankfurterApi::parseDate($entry['end_date'] ?? null)->format('Y-m-d'),
            ];
        }

        return $entries;
    }
}
