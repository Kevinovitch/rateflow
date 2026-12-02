<?php

declare(strict_types=1);

namespace App\Infrastructure\ExchangeRate\Frankfurter;

use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Ce que les adaptateurs partagent de l'API v2 de Frankfurter (docs/adr/0013-frankfurter-api-v2-taux-bce.md).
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

    /**
     * La v2 répond 404 {"status":404,"message":"not found"} pour une devise que la BCE ne cote pas
     * (KWD, ou RUB qu'elle ne publie plus), et 422 {"status":422,"message":"invalid currency: CHE"}
     * pour un code qu'elle ne connaît pas. Toute autre erreur 4xx rend le taux indisponible.
     */
    public static function meansUnsupportedCurrency(ClientExceptionInterface $exception): bool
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
