<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Money;

use App\Domain\Money\Currency;
use App\Domain\Money\Exception\InvalidCurrencyName;
use App\Domain\Money\NamedCurrency;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NamedCurrencyTest extends TestCase
{
    public function testKeepsTheCurrencyAndItsName(): void
    {
        $named = NamedCurrency::of(Currency::of('PLN'), 'Polish Złoty');

        self::assertSame('PLN', $named->currency()->code());
        self::assertSame('Polish Złoty', $named->name());
    }

    public function testTrimsTheName(): void
    {
        self::assertSame('Euro', NamedCurrency::of(Currency::of('EUR'), "  Euro\n")->name());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function blankNames(): iterable
    {
        yield 'vide' => [''];
        yield 'blancs seuls' => [" \t\n"];
    }

    #[DataProvider('blankNames')]
    public function testRefusesABlankName(string $name): void
    {
        $this->expectException(InvalidCurrencyName::class);
        $this->expectExceptionMessage('The name of currency EUR must not be blank.');

        NamedCurrency::of(Currency::of('EUR'), $name);
    }
}
