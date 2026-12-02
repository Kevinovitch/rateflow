<?php

declare(strict_types=1);

namespace App\Domain\Money;

use App\Domain\Money\Exception\CurrencyMismatch;
use App\Domain\Money\Exception\InvalidAmount;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Money\Currency as BrickCurrency;
use Brick\Money\Money as BrickMoney;

/**
 * Montant exact dans une devise, à la précision par défaut de celle-ci (EUR 2, JPY 0, KWD 3).
 *
 * Le Brick\Money\Money encapsulé n'apparaît dans aucune signature publique (ADR 0002).
 * Aucune contrainte de signe : « montant > 0 » est une règle des cas d'usage, pas de la valeur.
 */
final readonly class Money
{
    /** Décimal canonique : signe « - » facultatif, séparateur « . », ni exposant ni fraction. */
    private const string DECIMAL_PATTERN = '/^-?\d+(\.\d+)?$/D';

    private function __construct(
        private BrickMoney $money,
        private Currency $currency,
    ) {}

    /**
     * @throws InvalidAmount si le montant n'est pas décimal ou exige un arrondi dans cette devise
     */
    public static function of(string $amount, Currency $currency): self
    {
        if (1 !== preg_match(self::DECIMAL_PATTERN, $amount)) {
            throw InvalidAmount::notDecimal($amount);
        }

        $brickCurrency = BrickCurrency::of($currency->code());

        try {
            return new self(BrickMoney::of($amount, $brickCurrency), $currency);
        } catch (RoundingNecessaryException $exception) {
            throw InvalidAmount::tooPrecise($amount, $currency, $brickCurrency->getDefaultFractionDigits(), $exception);
        }
    }

    /**
     * @return numeric-string montant à l'échelle de la devise, par exemple « 12.50 » ou « 1000 » (JPY)
     */
    public function amount(): string
    {
        return $this->money->getAmount()->toString();
    }

    public function currency(): Currency
    {
        return $this->currency;
    }

    /**
     * Strictement supérieur à zéro.
     */
    public function isPositive(): bool
    {
        return $this->money->isPositive();
    }

    /**
     * Comparaison exacte, sans passer par un float.
     *
     * @throws CurrencyMismatch si les deux montants ne sont pas dans la même devise
     */
    public function isGreaterThan(self $other): bool
    {
        if (!$this->currency->equals($other->currency)) {
            throw CurrencyMismatch::cannotCompare($this->currency, $other->currency);
        }

        return $this->money->isGreaterThan($other->money);
    }

    public function equals(self $other): bool
    {
        // Brick lève une exception si les devises diffèrent : on les compare d'abord
        return $this->currency->equals($other->currency)
            && $this->money->isEqualTo($other->money);
    }
}
