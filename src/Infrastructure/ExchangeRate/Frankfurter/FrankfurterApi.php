<?php

declare(strict_types=1);

namespace App\Infrastructure\ExchangeRate\Frankfurter;

/**
 * Ce que les deux adaptateurs partagent de l'API v2 de Frankfurter (docs/adr/0013-frankfurter-api-v2-taux-bce.md).
 *
 * Sans paramètre « providers », la v2 sert des taux mélangés de 112 sources, arrondis par Frankfurter
 * et publiés tout au long de la journée : ni la précision de l'ADR 0010 ni l'expiration à 16:30
 * Europe/Berlin de l'ADR 0011 ne tiendraient. Toutes les requêtes sont donc restreintes à la BCE.
 */
final class FrankfurterApi
{
    /** Paramètre obligatoire de chaque requête : taux de référence officiels de la BCE, et eux seuls. */
    public const array QUERY = ['providers' => 'ecb'];

    private function __construct() {}

    /**
     * Date « Y-m-d » d'une réponse, à minuit UTC.
     *
     * @throws \UnexpectedValueException
     */
    public static function parseDate(mixed $date): \DateTimeImmutable
    {
        if (!\is_string($date)) {
            throw new \UnexpectedValueException('Frankfurter response date is not a string.');
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('UTC'));

        // Le format seul accepterait « 2026-02-30 » (reporté au 2 mars)
        if (false === $parsed || $parsed->format('Y-m-d') !== $date) {
            throw new \UnexpectedValueException(sprintf('Frankfurter response date "%s" is not a Y-m-d date.', $date));
        }

        return $parsed;
    }
}
