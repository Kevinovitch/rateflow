<?php

declare(strict_types=1);

namespace App\Infrastructure\ExchangeRate\Frankfurter;

/**
 * Réponse de GET /v2/rates?base=&quotes=&from=&to=&providers=ecb, interne à l'adaptateur : une liste
 * d'objets de la forme de GET /v2/rate/{base}/{quote}, du plus ancien au plus récent, par exemple
 * [{"date":"2026-11-30","base":"EUR","quote":"USD","rate":1.0894},{"date":"2026-12-01",...}].
 *
 * Chaque objet est relu par PairRateResponse, qui garde le taux tel qu'il est écrit, sans float
 * (ADR 0010) : les objets, plats, sont découpés dans le corps brut, et leur nombre doit être celui
 * des éléments de la liste décodée (un objet imbriqué ferait échouer cette vérification).
 */
final readonly class TimeSeriesResponse
{
    /** Un objet JSON sans objet ni tableau imbriqué */
    private const string FLAT_OBJECT_PATTERN = '/\{[^{}\[\]]*\}/';

    private function __construct() {}

    /**
     * Vrai pour une liste vide : la v2 répond ainsi, en 200, pour une devise que la BCE ne cote pas
     * (KWD) ou ne publie plus (RUB), mais aussi pour une période où elle n'a rien publié.
     */
    public static function isEmpty(string $json): bool
    {
        return PairRateResponse::isEmpty($json);
    }

    /**
     * @return list<PairRateResponse>
     *
     * @throws \UnexpectedValueException si le corps n'est pas une liste d'objets complets
     */
    public static function fromJson(string $json): array
    {
        try {
            $data = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \UnexpectedValueException('Frankfurter response is not valid JSON.', previous: $exception);
        }

        if (!\is_array($data) || !array_is_list($data)) {
            throw new \UnexpectedValueException('Frankfurter response is not a JSON array.');
        }

        preg_match_all(self::FLAT_OBJECT_PATTERN, $json, $matches);
        if (\count($matches[0]) !== \count($data)) {
            throw new \UnexpectedValueException('Frankfurter response must be a list of flat objects.');
        }

        return array_map(PairRateResponse::fromJson(...), $matches[0]);
    }
}
