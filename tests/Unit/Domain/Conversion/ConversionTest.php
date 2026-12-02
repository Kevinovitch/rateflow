<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Conversion;

use App\Domain\Conversion\Conversion;
use App\Domain\Conversion\ConversionId;
use App\Domain\Conversion\Exception\InconsistentConversion;
use App\Domain\Money\Currency;
use App\Domain\Money\Exception\InvalidExchangeRate;
use App\Domain\Money\Money;
use App\Domain\User\UserId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConversionTest extends TestCase
{
    private const string ID = '5c2e9d14-3b7a-4f86-8e21-9d0c4b6a1f37';
    private const string USER = '0b8f5a5e-6f0e-4d52-9a3c-2f1d6c7e8a91';

    public function testKeepsEverythingAsPerformed(): void
    {
        $id = ConversionId::fromString(self::ID);
        $userId = UserId::fromString(self::USER);
        $rateDate = new \DateTimeImmutable('2026-12-01');
        $performedAt = new \DateTimeImmutable('2026-12-02 09:15:00');

        $conversion = Conversion::performed(
            $id,
            $userId,
            Money::of('100', Currency::of('EUR')),
            Money::of('108.50', Currency::of('USD')),
            '1.085',
            $rateDate,
            $performedAt,
        );

        self::assertSame($id, $conversion->id());
        self::assertSame($userId, $conversion->userId());
        self::assertTrue($conversion->source()->equals(Money::of('100.00', Currency::of('EUR'))));
        self::assertSame('100.00', $conversion->source()->amount());
        self::assertTrue($conversion->converted()->equals(Money::of('108.50', Currency::of('USD'))));
        self::assertSame('1.085', $conversion->rate());
        self::assertSame($rateDate, $conversion->rateDate());
        self::assertSame($performedAt, $conversion->performedAt());
    }

    public function testSameCurrencyIsRepresentableAtRateOne(): void
    {
        $eur = Money::of('100.00', Currency::of('EUR'));

        $conversion = self::performedAt('1', $eur, $eur);

        self::assertSame('1', $conversion->rate());
        self::assertTrue($conversion->source()->equals($conversion->converted()));
    }

    public function testKeepsCurrencyPrecisionOfEachAmount(): void
    {
        $conversion = self::performedAt('162.34', Money::of('100', Currency::of('EUR')), Money::of('16234', Currency::of('JPY')));

        self::assertSame('100.00', $conversion->source()->amount());
        self::assertSame('16234', $conversion->converted()->amount());
        self::assertSame('JPY', $conversion->converted()->currency()->code());
    }

    public function testAcceptsRateWithTwelveDecimals(): void
    {
        // 1 000 000 × 0.000049935123 = 49.935123 → 49.94 EUR
        $conversion = self::performedAt('0.000049935123', Money::of('1000000', Currency::of('IDR')), Money::of('49.94', Currency::of('EUR')));

        self::assertSame('0.000049935123', $conversion->rate());
        self::assertSame('49.94', $conversion->converted()->amount());
    }

    public function testTrailingZerosAreNotSignificant(): void
    {
        // 13 décimales écrites, 4 significatives (ADR 0010)
        self::assertSame('1.085', self::performedAt('1.0850000000000')->rate());

        $eur = Money::of('100', Currency::of('EUR'));
        self::assertSame('1', self::performedAt('1.000', $eur, $eur)->rate());
    }

    /**
     * @return iterable<string, array{string, string, string, string, string, string}>
     */
    public static function consistentConversions(): iterable
    {
        yield 'EUR → USD' => ['100', 'EUR', '108.50', 'USD', '1.085', 'exact'];
        yield 'EUR → EUR au taux 1' => ['100', 'EUR', '100.00', 'EUR', '1', 'identité'];
        yield 'EUR → JPY, aucune décimale' => ['100', 'EUR', '16234', 'JPY', '162.34', 'exact'];
        yield 'JPY → EUR' => ['1000', 'JPY', '6.16', 'EUR', '0.006159911', '6.159911 arrondi'];
        yield 'demi pair vers le bas' => ['1', 'EUR', '0.12', 'USD', '0.125', '0.125 → 0.12'];
        yield 'demi pair vers le haut' => ['1', 'EUR', '0.14', 'USD', '0.135', '0.135 → 0.14'];
        yield 'demi pair vers l\'entier pair (JPY)' => ['1', 'EUR', '162', 'JPY', '162.5', '162.5 → 162'];
        yield 'taux à 12 décimales' => ['1000000', 'IDR', '49.94', 'EUR', '0.000049935123', '49.935123 → 49.94'];
        yield 'KWD, trois décimales' => ['100', 'EUR', '33.333', 'KWD', '0.33333', '33.333'];
    }

    #[DataProvider('consistentConversions')]
    public function testAcceptsConvertedAmountThatFollowsTheRate(string $amount, string $source, string $converted, string $target, string $rate, string $why): void
    {
        $conversion = self::performedAt($rate, Money::of($amount, Currency::of($source)), Money::of($converted, Currency::of($target)));

        self::assertTrue($conversion->converted()->equals(Money::of($converted, Currency::of($target))), $why);
    }

    /**
     * @return iterable<string, array{string, string, string, string, string, string}>
     */
    public static function inconsistentConversions(): iterable
    {
        yield 'un centime de trop' => ['100', 'EUR', '108.51', 'USD', '1.085', 'Converting 100.00 EUR at rate 1.085 gives 108.50 USD, not 108.51 USD.'];
        yield 'demi supérieur au lieu du demi pair' => ['1', 'EUR', '0.13', 'USD', '0.125', 'Converting 1.00 EUR at rate 0.125 gives 0.12 USD, not 0.13 USD.'];
        yield 'EUR → EUR avec un autre montant' => ['100', 'EUR', '99.99', 'EUR', '1', 'Converting 100.00 EUR at rate 1 gives 100.00 EUR, not 99.99 EUR.'];
        yield 'EUR → EUR à un taux autre que 1' => ['100', 'EUR', '100.00', 'EUR', '1.01', 'Converting 100.00 EUR at rate 1.01 gives 101.00 EUR, not 100.00 EUR.'];
        yield 'JPY arrondi au-dessus' => ['100', 'EUR', '16235', 'JPY', '162.34', 'Converting 100.00 EUR at rate 162.34 gives 16234 JPY, not 16235 JPY.'];
        yield 'taux à 12 décimales tronqué' => ['1000000', 'IDR', '49.93', 'EUR', '0.000049935123', 'Converting 1000000.00 IDR at rate 0.000049935123 gives 49.94 EUR, not 49.93 EUR.'];
    }

    #[DataProvider('inconsistentConversions')]
    public function testRejectsConvertedAmountThatDoesNotFollowTheRate(string $amount, string $source, string $converted, string $target, string $rate, string $message): void
    {
        $this->expectException(InconsistentConversion::class);
        $this->expectExceptionMessage($message);

        self::performedAt($rate, Money::of($amount, Currency::of($source)), Money::of($converted, Currency::of($target)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidRates(): iterable
    {
        yield '13 décimales' => ['0.0000499351234', 'Exchange rate "0.0000499351234" has more than 12 decimals.'];
        yield 'nul' => ['0', 'Exchange rate "0" must be strictly positive.'];
        yield 'nul avec décimales' => ['0.000', 'Exchange rate "0.000" must be strictly positive.'];
        yield 'négatif' => ['-1.085', 'Exchange rate "-1.085" must be strictly positive.'];
        yield 'vide' => ['', 'Exchange rate "" is not a decimal number (expected digits with an optional "." separator, e.g. "1.0842").'];
        yield 'exposant' => ['1e3', 'Exchange rate "1e3" is not a decimal number (expected digits with an optional "." separator, e.g. "1.0842").'];
        yield 'virgule' => ['1,085', 'Exchange rate "1,085" is not a decimal number (expected digits with an optional "." separator, e.g. "1.0842").'];
        yield 'retour à la ligne final' => ["1.085\n", "Exchange rate \"1.085\n\" is not a decimal number (expected digits with an optional \".\" separator, e.g. \"1.0842\")."];
    }

    #[DataProvider('invalidRates')]
    public function testRejectsInvalidRate(string $rate, string $message): void
    {
        $this->expectException(InvalidExchangeRate::class);
        $this->expectExceptionMessage($message);

        self::performedAt($rate);
    }

    private static function performedAt(string $rate, ?Money $source = null, ?Money $converted = null): Conversion
    {
        return Conversion::performed(
            ConversionId::fromString(self::ID),
            UserId::fromString(self::USER),
            $source ?? Money::of('100.00', Currency::of('EUR')),
            $converted ?? Money::of('108.50', Currency::of('USD')),
            $rate,
            new \DateTimeImmutable('2026-12-01'),
            new \DateTimeImmutable('2026-12-02 09:15:00'),
        );
    }
}
