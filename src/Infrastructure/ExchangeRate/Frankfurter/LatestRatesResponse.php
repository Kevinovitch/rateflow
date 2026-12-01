<?php

declare(strict_types=1);

namespace App\Infrastructure\ExchangeRate\Frankfurter;

/**
 * Réponse de GET /latest, interne à l'adaptateur, par exemple :
 * {"amount":1.0,"base":"EUR","date":"2026-12-01","rates":{"USD":1.0907}}.
 *
 * Frankfurter envoie les taux en nombres JSON : json_decode() les convertirait en float et
 * perdrait leur écriture exacte. Le JSON décodé sert à valider la structure, et chaque taux
 * est relu tel qu'il est écrit dans le corps de la réponse.
 */
final readonly class LatestRatesResponse
{
    /** Objet « rates » : des paires code/nombre, sans objet imbriqué. */
    private const string RATES_OBJECT_PATTERN = '/"rates"\s*:\s*\{([^{}]*)\}/';

    /** Une entrée de « rates », le nombre étant capturé selon la grammaire JSON. */
    private const string RATE_ENTRY_PATTERN = '/"([^"\\\\]+)"\s*:\s*(-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?)/';

    /**
     * @param array<string, string> $rates nombres tels qu'écrits par Frankfurter, indexés par code de devise
     */
    private function __construct(
        public string $base,
        public \DateTimeImmutable $date,
        public array $rates,
    ) {}

    /**
     * @throws \UnexpectedValueException si le corps n'est pas du JSON valide ou s'il manque un champ attendu
     */
    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \UnexpectedValueException('Frankfurter response is not valid JSON.', previous: $exception);
        }

        if (!\is_array($data)) {
            throw new \UnexpectedValueException('Frankfurter response is not a JSON object.');
        }

        $base = $data['base'] ?? null;
        $date = $data['date'] ?? null;
        $rates = $data['rates'] ?? null;

        if (!\is_string($base) || !\is_string($date) || !\is_array($rates)) {
            throw new \UnexpectedValueException('Frankfurter response lacks "base", "date" or "rates".');
        }

        return new self($base, self::parseDate($date), self::rawRates($json, $rates));
    }

    private static function parseDate(string $date): \DateTimeImmutable
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('UTC'));

        // Le format seul accepterait « 2026-02-30 » (reporté au 2 mars)
        if (false === $parsed || $parsed->format('Y-m-d') !== $date) {
            throw new \UnexpectedValueException(sprintf('Frankfurter response date "%s" is not a Y-m-d date.', $date));
        }

        return $parsed;
    }

    /**
     * @param array<mixed> $decodedRates « rates » décodé, qui doit contenir exactement les mêmes codes
     *
     * @return array<string, string>
     */
    private static function rawRates(string $json, array $decodedRates): array
    {
        if (1 !== preg_match(self::RATES_OBJECT_PATTERN, $json, $object)) {
            throw new \UnexpectedValueException('Frankfurter response "rates" is not a flat object.');
        }

        preg_match_all(self::RATE_ENTRY_PATTERN, $object[1], $entries, \PREG_SET_ORDER);

        $rates = [];
        foreach ($entries as [, $code, $rate]) {
            $rates[$code] = $rate;
        }

        // Garde-fou : la lecture du texte doit retrouver ce que le décodage a vu, ni plus ni moins
        foreach ($decodedRates as $code => $rate) {
            if (!\is_string($code) || !isset($rates[$code]) || (!\is_int($rate) && !\is_float($rate))) {
                throw new \UnexpectedValueException('Frankfurter response "rates" must map currency codes to numbers.');
            }
        }

        if (\count($rates) !== \count($decodedRates)) {
            throw new \UnexpectedValueException('Frankfurter response "rates" must map currency codes to numbers.');
        }

        return $rates;
    }
}
