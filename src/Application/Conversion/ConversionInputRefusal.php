<?php

declare(strict_types=1);

namespace App\Application\Conversion;

/**
 * Motif d'un champ refusé par ConvertCurrencyHandler (RFL-27), à côté de son message en anglais.
 *
 * Les adaptateurs d'entrée qui ne rendent pas le message tel quel (le front, en français) choisissent
 * le leur d'après le motif, sans refaire la validation ni lire le message
 * (docs/adr/0021-echecs-de-conversion-lus-par-le-front.md).
 */
enum ConversionInputRefusal
{
    /** Montant qui n'est pas une chaîne décimale (« 1e3 », « 100,50 », « +100 ») */
    case AmountNotDecimal;
    /** Plus de décimales que la devise source */
    case AmountTooPrecise;
    /** Montant nul ou négatif */
    case AmountNotPositive;
    /** Montant au-delà de ConvertCurrencyHandler::MAX_AMOUNT */
    case AmountTooLarge;
    /** Code qui n'est pas un code ISO 4217 en circulation */
    case UnknownCurrency;
    /** Devise ISO 4217 absente du catalogue des devises */
    case UnavailableCurrency;
}
