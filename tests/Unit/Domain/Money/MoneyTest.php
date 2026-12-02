<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Money;

use App\Domain\Money\Currency;
use App\Domain\Money\Exception\CurrencyMismatch;
use App\Domain\Money\Exception\InvalidAmount;
use App\Domain\Money\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function amountsAtCurrencyPrecision(): iterable
    {
        // [devise, montant saisi, montant attendu à l'échelle de la devise]
        yield 'EUR, 2 décimales' => ['EUR', '12.34', '12.34'];
        yield 'EUR, entier complété' => ['EUR', '12', '12.00'];
        yield 'EUR, zéro superflu toléré' => ['EUR', '12.500', '12.50'];
        yield 'EUR, zéro' => ['EUR', '0', '0.00'];
        yield 'EUR, négatif' => ['EUR', '-3.5', '-3.50'];
        yield 'JPY, 0 décimale' => ['JPY', '1500', '1500'];
        yield 'JPY, décimale nulle tolérée' => ['JPY', '1500.0', '1500'];
        yield 'KWD, 3 décimales' => ['KWD', '1.234', '1.234'];
        yield 'KWD, entier complété' => ['KWD', '7', '7.000'];
    }

    #[DataProvider('amountsAtCurrencyPrecision')]
    public function testUsesDefaultPrecisionOfCurrency(string $code, string $amount, string $expected): void
    {
        $money = Money::of($amount, Currency::of($code));

        self::assertSame($expected, $money->amount());
        self::assertTrue($money->currency()->equals(Currency::of($code)));
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function tooPreciseAmounts(): iterable
    {
        yield 'EUR, 3 décimales' => ['EUR', '12.345', 2];
        yield 'JPY, 1 décimale' => ['JPY', '1500.5', 0];
        yield 'KWD, 4 décimales' => ['KWD', '1.2345', 3];
    }

    #[DataProvider('tooPreciseAmounts')]
    public function testRejectsAmountThatWouldNeedRounding(string $code, string $amount, int $fractionDigits): void
    {
        $this->expectException(InvalidAmount::class);
        $this->expectExceptionMessage(sprintf('Amount "%s" has more than %d decimal(s), the precision of %s.', $amount, $fractionDigits, $code));

        Money::of($amount, Currency::of($code));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonDecimalAmounts(): iterable
    {
        yield 'vide' => [''];
        yield 'texte' => ['abc'];
        yield 'virgule' => ['12,50'];
        yield 'notation scientifique' => ['1e3'];
        yield 'fraction' => ['1/2'];
        yield 'sans partie entière' => ['.5'];
        yield 'point final' => ['5.'];
        yield 'signe plus' => ['+5'];
        yield 'espace' => [' 5'];
        yield 'retour à la ligne final' => ["5\n"];
    }

    #[DataProvider('nonDecimalAmounts')]
    public function testRejectsNonDecimalAmount(string $amount): void
    {
        $this->expectException(InvalidAmount::class);
        $this->expectExceptionMessage(sprintf('"%s" is not a decimal amount', $amount));

        Money::of($amount, Currency::of('EUR'));
    }

    public function testEqualsComparesAmountAndCurrency(): void
    {
        $eur = Currency::of('EUR');

        self::assertTrue(Money::of('10', $eur)->equals(Money::of('10.00', $eur)));
        self::assertFalse(Money::of('10', $eur)->equals(Money::of('10.01', $eur)));
        self::assertFalse(Money::of('10', $eur)->equals(Money::of('10', Currency::of('USD'))));
    }

    public function testIsPositiveOnlyAboveZero(): void
    {
        $eur = Currency::of('EUR');

        self::assertTrue(Money::of('0.01', $eur)->isPositive());
        self::assertFalse(Money::of('0', $eur)->isPositive());
        self::assertFalse(Money::of('-0.01', $eur)->isPositive());
    }

    public function testIsGreaterThanComparesExactly(): void
    {
        $eur = Currency::of('EUR');
        $limit = Money::of('1000000000', $eur);

        self::assertTrue(Money::of('1000000000.01', $eur)->isGreaterThan($limit));
        self::assertFalse(Money::of('1000000000.00', $eur)->isGreaterThan($limit));
        self::assertFalse(Money::of('999999999.99', $eur)->isGreaterThan($limit));
        // Au-delà de la précision d'un float (2^53) : la comparaison reste exacte
        self::assertTrue(Money::of('90071992547409.93', $eur)->isGreaterThan(Money::of('90071992547409.92', $eur)));
    }

    public function testIsGreaterThanRefusesAnotherCurrency(): void
    {
        $this->expectExceptionObject(CurrencyMismatch::cannotCompare(Currency::of('EUR'), Currency::of('USD')));

        Money::of('10', Currency::of('EUR'))->isGreaterThan(Money::of('5', Currency::of('USD')));
    }
}
