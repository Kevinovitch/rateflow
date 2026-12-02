<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Conversion;

use App\Application\Conversion\ConversionInputRefusal;
use App\Application\Conversion\ConversionUnavailability;
use App\Application\Conversion\InvalidConversionInput;
use App\Domain\Money\Currency;
use App\Domain\Money\Exception\CurrencyCatalogUnavailable;
use App\Domain\Money\Exception\ExchangeRateUnavailable;
use App\Domain\Money\Exception\InvalidAmount;
use App\Domain\Money\Exception\UnsupportedCurrency;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConversionUnavailabilityTest extends TestCase
{
    /**
     * @return iterable<string, array{\Throwable, ConversionUnavailability|null}>
     */
    public static function exceptions(): iterable
    {
        $eur = Currency::of('EUR');
        $usd = Currency::of('USD');

        yield 'aucun taux' => [ExchangeRateUnavailable::forPair($eur, $usd), ConversionUnavailability::RatesUnavailable];
        yield 'aucune liste des devises' => [CurrencyCatalogUnavailable::because(), ConversionUnavailability::RatesUnavailable];
        // Sous-classe d'ExchangeRateUnavailable, classée à part
        yield 'paire non cotée' => [UnsupportedCurrency::forPair($eur, $usd), ConversionUnavailability::PairNotQuoted];
        yield 'autre exception du Domain' => [InvalidAmount::notDecimal('x'), null];
        yield 'saisie refusée' => [InvalidConversionInput::withErrors(['amount' => [ConversionInputRefusal::AmountNotPositive, 'x']]), null];
        yield 'erreur quelconque' => [new \RuntimeException(), null];
    }

    #[DataProvider('exceptions')]
    public function testClassifiesDomainUnavailabilities(\Throwable $exception, ?ConversionUnavailability $expected): void
    {
        self::assertSame($expected, ConversionUnavailability::of($exception));
    }
}
