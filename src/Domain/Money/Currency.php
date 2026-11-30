<?php

declare(strict_types=1);

namespace App\Domain\Money;

use App\Domain\Money\Exception\InvalidCurrency;
use Brick\Money\Currency as BrickCurrency;
use Brick\Money\CurrencyType;
use Brick\Money\Exception\UnknownCurrencyException;

/**
 * Devise ISO 4217 en circulation.
 *
 * Le code doit être fourni en majuscules : la norme les impose, et normaliser ici
 * accepterait en silence des saisies approximatives. La normalisation éventuelle
 * d'une saisie utilisateur relève de la couche qui la reçoit (UI).
 * Les devises retirées (FRF, DEM...) sont refusées : on ne convertit que des devises en circulation.
 */
final readonly class Currency
{
    private function __construct(
        private string $code,
    ) {}

    /**
     * @throws InvalidCurrency
     */
    public static function of(string $code): self
    {
        try {
            $currency = BrickCurrency::of($code);
        } catch (UnknownCurrencyException $exception) {
            throw InvalidCurrency::unknownCode($code, $exception);
        }

        if (CurrencyType::IsoCurrent !== $currency->getCurrencyType()) {
            throw InvalidCurrency::unknownCode($code);
        }

        return new self($currency->getCurrencyCode());
    }

    public function code(): string
    {
        return $this->code;
    }

    public function equals(self $other): bool
    {
        return $this->code === $other->code;
    }
}
