<?php

declare(strict_types=1);

namespace App\Application\Conversion;

/**
 * Résultat d'une conversion, en chaînes, hors du domaine : montants et taux exacts, jamais de float.
 */
final readonly class ConversionResult
{
    /**
     * @param string $amount   montant converti, à la précision de la devise cible (« 108.50 »)
     * @param string $currency devise du montant converti, la devise cible
     * @param string $rate     taux appliqué, tel que publié (« 1.085 »), « 1 » entre deux devises identiques
     * @param string $rateDate date du taux, AAAA-MM-JJ
     * @param string $source   devise source
     * @param string $target   devise cible
     */
    public function __construct(
        public string $amount,
        public string $currency,
        public string $rate,
        public string $rateDate,
        public string $source,
        public string $target,
    ) {}
}
