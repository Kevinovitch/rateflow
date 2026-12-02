<?php

declare(strict_types=1);

namespace App\UI\Web\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * Nombres décimaux à la française pour le front (RFL-27) : virgule décimale, espace insécable (U+00A0)
 * entre les milliers.
 *
 * Présentation seulement : la valeur reçue est une chaîne décimale (« 1234.5 », « -0.25 »), celle
 * de l'Application ; elle est réécrite caractère par caractère, sans jamais passer par un float.
 * Aucun arrondi, aucune troncature : toutes ses décimales sont gardées. Une valeur qui n'est pas une
 * chaîne décimale (float, entier, « 1e3 », « 1,5 ») est refusée par une exception, plutôt
 * qu'affichée fausse.
 *
 * - fr_decimal : les décimales telles quelles (« 108.50 » → « 108,50 ») ;
 * - fr_rate : au moins RATE_MIN_DECIMALS décimales, complétées par des zéros (« 1.085 » → « 1,0850 »),
 *   jamais tronquées au-delà (« 0.000123456789 » → « 0,000123456789 »).
 */
final class DecimalExtension extends AbstractExtension
{
    public const int RATE_MIN_DECIMALS = 4;

    private const string DECIMAL_SEPARATOR = ',';
    private const string THOUSANDS_SEPARATOR = "\u{00A0}";
    private const string PATTERN = '/^(?<sign>-?)(?<integer>\d+)(?:\.(?<fraction>\d+))?$/D';

    public function getFilters(): array
    {
        return [
            new TwigFilter('fr_decimal', self::decimal(...)),
            new TwigFilter('fr_rate', self::rate(...)),
        ];
    }

    /**
     * @throws \InvalidArgumentException si la valeur n'est pas une chaîne décimale
     */
    public static function decimal(mixed $value): string
    {
        return self::format($value, 0);
    }

    /**
     * @throws \InvalidArgumentException si la valeur n'est pas une chaîne décimale
     */
    public static function rate(mixed $value): string
    {
        return self::format($value, self::RATE_MIN_DECIMALS);
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function format(mixed $value, int $minDecimals): string
    {
        if (!\is_string($value)) {
            throw new \InvalidArgumentException(\sprintf('A decimal string is expected, got %s.', get_debug_type($value)));
        }
        if (1 !== preg_match(self::PATTERN, $value, $parts)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a decimal string (e.g. "1234.50").', $value));
        }

        // Groupes de trois chiffres comptés depuis la droite
        $groups = array_map(strrev(...), array_reverse(str_split(strrev($parts['integer']), 3)));
        $formatted = $parts['sign'] . implode(self::THOUSANDS_SEPARATOR, $groups);

        $fraction = str_pad($parts['fraction'] ?? '', $minDecimals, '0');

        return '' === $fraction ? $formatted : $formatted . self::DECIMAL_SEPARATOR . $fraction;
    }
}
