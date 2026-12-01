<?php

declare(strict_types=1);

namespace App\Infrastructure\ExchangeRate\Frankfurter;

/**
 * Réponse de GET /v2/rate/{base}/{quote}?providers=ecb, interne à l'adaptateur, par exemple :
 * {"date":"2026-12-01","base":"EUR","quote":"USD","rate":1.0907}.
 *
 * Frankfurter envoie le taux en nombre JSON : json_decode() le convertirait en float et perdrait
 * son écriture exacte. Le JSON décodé sert à valider la structure, et le taux est relu tel qu'il
 * est écrit dans le corps de la réponse (ADR 0010).
 */
final readonly class PairRateResponse
{
    /** Le champ « rate », le nombre étant capturé selon la grammaire JSON. */
    private const string RATE_PATTERN = '/"rate"\s*:\s*(-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?)\s*[,}]/';

    /**
     * @param string $rate nombre tel qu'écrit par Frankfurter
     */
    private function __construct(
        public string $base,
        public string $quote,
        public \DateTimeImmutable $date,
        public string $rate,
    ) {}

    /**
     * @throws \UnexpectedValueException si le corps n'est pas du JSON valide ou s'il manque un champ attendu
     */
    public static function fromJson(string $json): self
    {
        $data = self::decode($json);

        $base = $data['base'] ?? null;
        $quote = $data['quote'] ?? null;
        $rate = $data['rate'] ?? null;

        if (!\is_string($base) || !\is_string($quote) || (!\is_int($rate) && !\is_float($rate))) {
            throw new \UnexpectedValueException('Frankfurter response lacks "base", "quote" or a numeric "rate".');
        }

        return new self($base, $quote, FrankfurterApi::parseDate($data['date'] ?? null), self::rawRate($json));
    }

    /**
     * Vrai pour une réponse 200 sans taux : un tableau JSON vide, forme que la v2 donne aux requêtes
     * sur une devise que la source ne cote pas (par exemple /v2/rates?quotes=RUB&providers=ecb).
     * Un objet vide « {} » n'en est pas un : c'est une réponse incomplète.
     */
    public static function isEmpty(string $json): bool
    {
        try {
            // Sans décodage associatif, « {} » devient un objet et seul « [] » un tableau vide
            return [] === json_decode($json, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }
    }

    /**
     * @return array<mixed>
     *
     * @throws \UnexpectedValueException
     */
    private static function decode(string $json): array
    {
        try {
            $data = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \UnexpectedValueException('Frankfurter response is not valid JSON.', previous: $exception);
        }

        if (!\is_array($data) || array_is_list($data)) {
            throw new \UnexpectedValueException('Frankfurter response is not a JSON object.');
        }

        return $data;
    }

    /**
     * @throws \UnexpectedValueException
     */
    private static function rawRate(string $json): string
    {
        // Exactement un champ « rate » : un objet imbriqué (expand=providers) en ajouterait d'autres
        if (1 !== preg_match_all(self::RATE_PATTERN, $json, $matches) || 1 !== substr_count($json, '"rate"')) {
            throw new \UnexpectedValueException('Frankfurter response must hold exactly one "rate" number.');
        }

        return $matches[1][0];
    }
}
