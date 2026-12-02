<?php

declare(strict_types=1);

namespace App\Application\Conversion;

use App\Domain\Money\Exception\CurrencyCatalogUnavailable;
use App\Domain\Money\Exception\ExchangeRateUnavailable;
use App\Domain\Money\Exception\UnsupportedCurrency;

/**
 * Pourquoi une conversion, ou la liste des devises qui la prépare, n'a pas pu aboutir (RFL-27).
 *
 * Lit les exceptions du Domain (ExchangeRateUnavailable, UnsupportedCurrency,
 * CurrencyCatalogUnavailable) pour les adaptateurs d'entrée qui ne peuvent pas les connaître : le
 * front (couche UIWeb de deptrac.yaml) ne dépend que de l'Application. Les handlers et l'API ne
 * changent pas : l'API traduit toujours ces exceptions par exception_to_status
 * (docs/adr/0021-echecs-de-conversion-lus-par-le-front.md).
 */
enum ConversionUnavailability
{
    /** Ni taux ni liste des devises, frais ou derniers connus (ADR 0011) : réessayer plus tard peut aboutir */
    case RatesUnavailable;
    /** La source des taux ne cote pas la paire : réessayer ne servirait à rien */
    case PairNotQuoted;

    /**
     * @return self|null null si l'exception n'est pas une indisponibilité des taux ou des devises
     */
    public static function of(\Throwable $exception): ?self
    {
        return match (true) {
            // Sous-classe d'ExchangeRateUnavailable : à tester avant elle
            $exception instanceof UnsupportedCurrency => self::PairNotQuoted,
            $exception instanceof ExchangeRateUnavailable,
            $exception instanceof CurrencyCatalogUnavailable => self::RatesUnavailable,
            default => null,
        };
    }
}
