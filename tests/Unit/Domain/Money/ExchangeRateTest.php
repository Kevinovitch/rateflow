<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Money;

use App\Domain\Money\Currency;
use App\Domain\Money\Exception\CurrencyMismatch;
use App\Domain\Money\Exception\InvalidExchangeRate;
use App\Domain\Money\ExchangeRate;
use App\Domain\Money\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExchangeRateTest extends TestCase
{
    public function testExposesItsComponents(): void
    {
        $date = new \DateTimeImmutable('2026-11-27');
        $rate = ExchangeRate::of(Currency::of('EUR'), Currency::of('USD'), '1.084200', $date);

        self::assertSame('EUR', $rate->base()->code());
        self::assertSame('USD', $rate->quote()->code());
        self::assertSame('1.0842', $rate->rate());
        self::assertSame($date, $rate->date());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validRates(): iterable
    {
        yield 'entier' => ['160', '160'];
        yield '6 décimales' => ['0.000123', '0.000123'];
        // Taux réel publié par Frankfurter pour IDR -> EUR, conservé sans arrondi
        yield '9 décimales (IDR -> EUR)' => ['0.000049935', '0.000049935'];
        yield '12 décimales' => ['0.000000000001', '0.000000000001'];
        yield '12 décimales, partie entière' => ['1.123456789012', '1.123456789012'];
        yield 'zéros non significatifs au-delà de 12 décimales' => ['1.25000000000000', '1.25'];
    }

    #[DataProvider('validRates')]
    public function testAcceptsPositiveRateWithAtMostTwelveDecimalsWithoutRounding(string $rate, string $expected): void
    {
        self::assertSame($expected, $this->rate('EUR', 'USD', $rate)->rate());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidRates(): iterable
    {
        yield 'nul' => ['0', 'must be strictly positive'];
        yield 'nul avec décimales' => ['0.000000', 'must be strictly positive'];
        yield 'négatif' => ['-1.5', 'must be strictly positive'];
        yield '13 décimales' => ['0.0000000000001', 'has more than 12 decimals'];
        yield '13 décimales, jamais arrondi à 12' => ['1.1234567890125', 'has more than 12 decimals'];
        yield 'non numérique' => ['abc', 'is not a decimal number'];
        yield 'vide' => ['', 'is not a decimal number'];
        yield 'virgule' => ['1,08', 'is not a decimal number'];
        yield 'notation scientifique' => ['1e-3', 'is not a decimal number'];
    }

    #[DataProvider('invalidRates')]
    public function testRejectsInvalidRate(string $rate, string $reason): void
    {
        $this->expectException(InvalidExchangeRate::class);
        $this->expectExceptionMessage(sprintf('Exchange rate "%s" %s', $rate, $reason));

        $this->rate('EUR', 'USD', $rate);
    }

    public function testRejectsSameBaseAndQuote(): void
    {
        $this->expectException(InvalidExchangeRate::class);
        $this->expectExceptionMessage('An exchange rate needs two different currencies, got EUR twice.');

        $this->rate('EUR', 'EUR', '1');
    }

    /**
     * @return iterable<string, array{string, string, string, string, string}>
     */
    public static function conversions(): iterable
    {
        // [base, cotation, taux, montant, résultat attendu]
        yield 'cas simple' => ['EUR', 'USD', '1.0842', '100.00', '108.42'];
        yield 'égalité vers le pair inférieur : 2,345 → 2,34' => ['EUR', 'USD', '0.5', '4.69', '2.34'];
        yield 'égalité vers le pair supérieur : 2,355 → 2,36' => ['EUR', 'USD', '0.5', '4.71', '2.36'];
        yield 'hors égalité, au plus proche (3,337 → 3,34)' => ['EUR', 'USD', '0.3337', '10.00', '3.34'];
        yield 'négatif, égalité vers le pair' => ['EUR', 'USD', '0.5', '-4.69', '-2.34'];
        yield 'JPY, égalité vers le pair inférieur : 2,5 → 2' => ['USD', 'JPY', '2', '1.25', '2'];
        yield 'JPY, égalité vers le pair supérieur : 3,5 → 4' => ['USD', 'JPY', '2', '1.75', '4'];
        yield 'depuis JPY vers EUR' => ['JPY', 'EUR', '0.006125', '1000', '6.12'];
        yield 'vers KWD, 3 décimales' => ['EUR', 'KWD', '0.3345', '10.00', '3.345'];
        // 1 000 000 × 0,000049935 = 49,935 : seul le montant est arrondi, à la précision de l'EUR
        yield 'IDR vers EUR, taux à 9 décimales' => ['IDR', 'EUR', '0.000049935', '1000000', '49.94'];
        yield 'taux à 12 décimales : 112,3456789012 → 112,35' => ['EUR', 'USD', '1.123456789012', '100.00', '112.35'];
    }

    #[DataProvider('conversions')]
    public function testConvertsWithBankersRoundingToQuotePrecision(string $base, string $quote, string $rate, string $amount, string $expected): void
    {
        $converted = $this->rate($base, $quote, $rate)->convert(Money::of($amount, Currency::of($base)));

        self::assertSame($expected, $converted->amount());
        self::assertSame($quote, $converted->currency()->code());
    }

    public function testConversionLeavesOriginalMoneyUnchanged(): void
    {
        $original = Money::of('100.00', Currency::of('EUR'));

        $converted = $this->rate('EUR', 'USD', '1.0842')->convert($original);

        self::assertNotSame($original, $converted);
        self::assertSame('100.00', $original->amount());
        self::assertSame('EUR', $original->currency()->code());
        self::assertTrue($original->equals(Money::of('100', Currency::of('EUR'))));
    }

    public function testRejectsMoneyNotInBaseCurrency(): void
    {
        $this->expectException(CurrencyMismatch::class);
        $this->expectExceptionMessage('Cannot convert an amount in USD with a rate whose base currency is EUR.');

        $this->rate('EUR', 'USD', '1.0842')->convert(Money::of('10', Currency::of('USD')));
    }

    private function rate(string $base, string $quote, string $rate): ExchangeRate
    {
        return ExchangeRate::of(Currency::of($base), Currency::of($quote), $rate, new \DateTimeImmutable('2026-11-27'));
    }
}
