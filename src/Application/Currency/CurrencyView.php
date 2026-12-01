<?php

declare(strict_types=1);

namespace App\Application\Currency;

use App\Domain\Money\NamedCurrency;

/**
 * Modèle de lecture d'une devise : son code ISO 4217 et son nom, en chaînes, hors du domaine.
 */
final readonly class CurrencyView
{
    public function __construct(
        public string $code,
        public string $name,
    ) {}

    public static function of(NamedCurrency $currency): self
    {
        return new self($currency->currency()->code(), $currency->name());
    }
}
