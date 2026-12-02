<?php

declare(strict_types=1);

namespace App\Domain\Conversion;

use App\Domain\Conversion\Exception\InconsistentConversion;
use App\Domain\Money\Currency;
use App\Domain\Money\Exception\InvalidExchangeRate;
use App\Domain\Money\ExchangeRate;
use App\Domain\Money\Money;
use App\Domain\User\UserId;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Brick\Money\Money as BrickMoney;

/**
 * Conversion effectuée par un utilisateur, telle qu'elle lui a été rendue : montant source, montant
 * converti, taux appliqué et sa date, instant de la conversion.
 *
 * Le taux est un décimal exact, pas un ExchangeRate : une conversion entre deux devises identiques
 * (EUR → EUR, taux 1) doit être représentable, ce qu'ExchangeRate refuse
 * (docs/adr/0015-historique-des-conversions-sur-evenement.md). Il obéit aux mêmes règles de
 * précision (ADR 0010) : strictement positif, au plus ExchangeRate::MAX_DECIMALS décimales,
 * jamais arrondi.
 *
 * Le montant converti doit découler du taux : montant source × taux, calculé en décimal exact puis
 * arrondi une seule fois au demi pair (HalfEven) à la précision de la devise cible, comme
 * ExchangeRate::convert() (ADR 0010). Une conversion incohérente avec son taux est refusée.
 *
 * Montants et taux sont gardés en chaînes décimales, les devises en Currency : de quoi les relire
 * sans perte, sans float. Les accesseurs rendent les value objects (Money) et le taux sans zéro
 * non significatif, quelle que soit l'échelle relue.
 *
 * Non déclarée final : Doctrine ORM génère pour chaque entité un proxy qui en hérite
 * (docs/adr/0008-doctrine-orm-mapping-xml.md). Elle n'est pas faite pour être étendue.
 *
 * @final
 */
class Conversion
{
    /** Même forme qu'ExchangeRate : chiffres, « . » facultatif, signe « - » accepté pour être refusé comme non positif. */
    private const string DECIMAL_PATTERN = '/^-?\d+(\.\d+)?$/D';

    /**
     * @param numeric-string $sourceAmount
     * @param numeric-string $convertedAmount
     * @param numeric-string $rate
     */
    private function __construct(
        private readonly ConversionId $id,
        private readonly UserId $userId,
        private readonly string $sourceAmount,
        private readonly Currency $sourceCurrency,
        private readonly string $convertedAmount,
        private readonly Currency $convertedCurrency,
        private readonly string $rate,
        private readonly \DateTimeImmutable $rateDate,
        private readonly \DateTimeImmutable $performedAt,
    ) {}

    /**
     * @param string             $rate        taux appliqué : 1 unité de la devise source vaut $rate unités de la devise cible
     * @param \DateTimeImmutable $rateDate    date du taux (seul le jour compte)
     * @param \DateTimeImmutable $performedAt instant de la conversion, distinct de la date du taux
     *
     * @throws InvalidExchangeRate    si le taux n'est pas décimal, pas strictement positif, ou a plus de 12 décimales
     * @throws InconsistentConversion si le montant converti n'est pas le montant source × taux, arrondi à la précision de la devise cible
     */
    public static function performed(
        ConversionId $id,
        UserId $userId,
        Money $source,
        Money $converted,
        string $rate,
        \DateTimeImmutable $rateDate,
        \DateTimeImmutable $performedAt,
    ): self {
        $rate = self::validRate($rate);
        self::assertConsistent($source, $converted, $rate);

        return new self(
            $id,
            $userId,
            $source->amount(),
            $source->currency(),
            $converted->amount(),
            $converted->currency(),
            $rate,
            $rateDate,
            $performedAt,
        );
    }

    public function id(): ConversionId
    {
        return $this->id;
    }

    public function userId(): UserId
    {
        return $this->userId;
    }

    public function source(): Money
    {
        return Money::of($this->sourceAmount, $this->sourceCurrency);
    }

    public function converted(): Money
    {
        return Money::of($this->convertedAmount, $this->convertedCurrency);
    }

    /**
     * @return numeric-string sans zéro non significatif, par exemple « 1.0842 », ou « 1 » entre deux devises identiques
     */
    public function rate(): string
    {
        return BigDecimal::of($this->rate)->strippedOfTrailingZeros()->toString();
    }

    public function rateDate(): \DateTimeImmutable
    {
        return $this->rateDate;
    }

    public function performedAt(): \DateTimeImmutable
    {
        return $this->performedAt;
    }

    /**
     * Même règle qu'ExchangeRate::convert(), qui ne vaut que pour deux devises distinctes : produit
     * exact en BigDecimal, puis un seul arrondi au demi pair à la précision de la devise cible.
     *
     * @param numeric-string $rate taux déjà validé
     *
     * @throws InconsistentConversion
     */
    private static function assertConsistent(Money $source, Money $converted, string $rate): void
    {
        $product = BigDecimal::of($source->amount())->multipliedBy($rate);
        $expected = Money::of(
            BrickMoney::of($product, $converted->currency()->code(), roundingMode: RoundingMode::HalfEven)->getAmount()->toString(),
            $converted->currency(),
        );

        if (!$expected->equals($converted)) {
            throw InconsistentConversion::convertedAmountDoesNotMatchRate($source, $converted, $rate, $expected);
        }
    }

    /**
     * @return numeric-string
     *
     * @throws InvalidExchangeRate
     */
    private static function validRate(string $rate): string
    {
        if (1 !== preg_match(self::DECIMAL_PATTERN, $rate)) {
            throw InvalidExchangeRate::notDecimal($rate);
        }

        $value = BigDecimal::of($rate)->strippedOfTrailingZeros();

        if (!$value->isPositive()) {
            throw InvalidExchangeRate::notPositive($rate);
        }

        if ($value->getScale() > ExchangeRate::MAX_DECIMALS) {
            throw InvalidExchangeRate::tooPrecise($rate, ExchangeRate::MAX_DECIMALS);
        }

        return $value->toString();
    }
}
