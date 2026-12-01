<?php

declare(strict_types=1);

namespace App\Domain\Money;

use App\Domain\Money\Exception\CurrencyMismatch;
use App\Domain\Money\Exception\InvalidExchangeRate;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Brick\Money\Money as BrickMoney;

/**
 * Taux de change à une date : 1 unité de la devise de base vaut $rate unités de la devise de cotation.
 *
 * Le taux est conservé exactement tel que publié, jamais arrondi ; seul le montant converti
 * l'est, à la précision de la devise de cotation (ADR 0010).
 */
final readonly class ExchangeRate
{
    /** Au-delà, le taux est refusé plutôt qu'arrondi (ADR 0010). */
    public const int MAX_DECIMALS = 12;

    private const string DECIMAL_PATTERN = '/^-?\d+(\.\d+)?$/D';

    private function __construct(
        private Currency $base,
        private Currency $quote,
        private BigDecimal $rate,
        private \DateTimeImmutable $date,
    ) {}

    /**
     * Les zéros non significatifs ne comptent pas dans la précision : « 1.2500000 » vaut « 1.25 ».
     *
     * @throws InvalidExchangeRate
     */
    public static function of(Currency $base, Currency $quote, string $rate, \DateTimeImmutable $date): self
    {
        if ($base->equals($quote)) {
            throw InvalidExchangeRate::sameCurrency($base);
        }

        if (1 !== preg_match(self::DECIMAL_PATTERN, $rate)) {
            throw InvalidExchangeRate::notDecimal($rate);
        }

        $value = BigDecimal::of($rate)->strippedOfTrailingZeros();

        if (!$value->isPositive()) {
            throw InvalidExchangeRate::notPositive($rate);
        }

        if ($value->getScale() > self::MAX_DECIMALS) {
            throw InvalidExchangeRate::tooPrecise($rate, self::MAX_DECIMALS);
        }

        return new self($base, $quote, $value, $date);
    }

    /**
     * Renvoie un nouveau Money dans la devise de cotation, arrondi au demi pair (arrondi bancaire)
     * à la précision de cette devise. Le produit est exact : un seul arrondi, à la fin.
     *
     * @throws CurrencyMismatch si le montant n'est pas dans la devise de base
     */
    public function convert(Money $money): Money
    {
        if (!$money->currency()->equals($this->base)) {
            throw CurrencyMismatch::cannotConvert($money->currency(), $this->base);
        }

        $converted = BrickMoney::of($money->amount(), $this->base->code())
            ->convertedTo($this->quote->code(), $this->rate, roundingMode: RoundingMode::HalfEven);

        return Money::of($converted->getAmount()->toString(), $this->quote);
    }

    public function base(): Currency
    {
        return $this->base;
    }

    public function quote(): Currency
    {
        return $this->quote;
    }

    /**
     * @return numeric-string sans zéro non significatif, par exemple « 1.0842 »
     */
    public function rate(): string
    {
        return $this->rate->toString();
    }

    public function date(): \DateTimeImmutable
    {
        return $this->date;
    }
}
