<?php

declare(strict_types=1);

namespace App\Domain\Money;

use App\Domain\Money\Exception\InvalidCurrencyName;

/**
 * Une devise et son nom usuel (par exemple USD, « United States Dollar »), tel que la source le fournit.
 *
 * Le nom est conservé tel quel, sans traduction : seuls les blancs qui l'entourent sont retirés.
 */
final readonly class NamedCurrency
{
    private function __construct(
        private Currency $currency,
        private string $name,
    ) {}

    /**
     * @throws InvalidCurrencyName si le nom est vide
     */
    public static function of(Currency $currency, string $name): self
    {
        $name = trim($name);
        if ('' === $name) {
            throw InvalidCurrencyName::blank($currency);
        }

        return new self($currency, $name);
    }

    public function currency(): Currency
    {
        return $this->currency;
    }

    public function name(): string
    {
        return $this->name;
    }
}
