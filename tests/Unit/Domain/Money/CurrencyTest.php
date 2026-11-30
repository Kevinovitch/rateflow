<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Money;

use App\Domain\Exception\DomainException;
use App\Domain\Money\Currency;
use App\Domain\Money\Exception\InvalidCurrency;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CurrencyTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function validCodes(): iterable
    {
        yield 'euro' => ['EUR'];
        yield 'dollar US' => ['USD'];
        yield 'yen (0 décimale)' => ['JPY'];
        yield 'dinar koweïtien (3 décimales)' => ['KWD'];
        yield 'franc suisse' => ['CHF'];
    }

    #[DataProvider('validCodes')]
    public function testAcceptsCurrentIsoCode(string $code): void
    {
        self::assertSame($code, Currency::of($code)->code());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidCodes(): iterable
    {
        yield 'code inconnu' => ['XYZ'];
        yield 'minuscules' => ['eur'];
        yield 'casse mixte' => ['Eur'];
        yield 'quatre lettres' => ['EURO'];
        yield 'deux lettres' => ['EU'];
        yield 'vide' => [''];
        yield 'espaces autour' => [' EUR '];
        yield 'code numérique' => ['978'];
        yield 'devise retirée (franc français)' => ['FRF'];
    }

    #[DataProvider('invalidCodes')]
    public function testRejectsInvalidCode(string $code): void
    {
        $this->expectException(InvalidCurrency::class);
        $this->expectExceptionMessage(sprintf('"%s" is not a current ISO 4217 currency code', $code));

        Currency::of($code);
    }

    public function testInvalidCurrencyIsADomainException(): void
    {
        $this->expectException(DomainException::class);

        Currency::of('XYZ');
    }

    public function testEqualsComparesCodes(): void
    {
        self::assertTrue(Currency::of('EUR')->equals(Currency::of('EUR')));
        self::assertFalse(Currency::of('EUR')->equals(Currency::of('USD')));
    }
}
