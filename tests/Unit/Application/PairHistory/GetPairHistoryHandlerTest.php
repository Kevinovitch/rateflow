<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\PairHistory;

use App\Application\PairHistory\DailyRateView;
use App\Application\PairHistory\GetPairHistory;
use App\Application\PairHistory\GetPairHistoryHandler;
use App\Application\PairHistory\InvalidPairHistoryQuery;
use App\Domain\Money\Currency;
use App\Domain\Money\Exception\ExchangeRateUnavailable;
use App\Domain\Money\Exception\UnsupportedCurrency;
use App\Domain\Money\ExchangeRate;
use App\Tests\Double\FrozenClock;
use App\Tests\Double\SpyRateHistoryProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GetPairHistoryHandlerTest extends TestCase
{
    private SpyRateHistoryProvider $provider;

    protected function setUp(): void
    {
        $this->provider = new SpyRateHistoryProvider(
            self::eurUsd('1.1172', '2026-10-30'),
            self::eurUsd('1.1216', '2026-11-02'),
            self::eurUsd('1.0957', '2026-11-27'),
            self::eurUsd('1.0894', '2026-11-30'),
            self::eurUsd('1.0907', '2026-12-01'),
            self::eurUsd('1.0856', '2026-12-02'),
        );
    }

    public function testReturnsThePublishedRatesOfTheLastMonthAsStrings(): void
    {
        $history = $this->handler('2026-12-02 18:00')(new GetPairHistory('EUR', 'USD', '1M'));

        self::assertSame('EUR', $history->from);
        self::assertSame('USD', $history->to);
        self::assertSame('1M', $history->period);
        self::assertEquals([
            new DailyRateView('2026-11-02', '1.1216'),
            new DailyRateView('2026-11-27', '1.0957'),
            new DailyRateView('2026-11-30', '1.0894'),
            new DailyRateView('2026-12-01', '1.0907'),
            new DailyRateView('2026-12-02', '1.0856'),
        ], $history->rates);
        self::assertSame([['base' => 'EUR', 'quote' => 'USD', 'firstDay' => '2026-11-02', 'lastDay' => '2026-12-02']], $this->provider->calls);
    }

    public function testRateKeepsAllItsPublishedDecimals(): void
    {
        $provider = new SpyRateHistoryProvider(ExchangeRate::of(Currency::of('IDR'), Currency::of('EUR'), '0.000049935', self::day('2026-12-01')));

        $history = (new GetPairHistoryHandler($provider, self::clock('2026-12-02 12:00')))(new GetPairHistory('IDR', 'EUR', '1W'));

        self::assertSame('0.000049935', $history->rates[0]->rate);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function periods(): iterable
    {
        yield '1W' => ['1W', '2026-11-25', '2026-12-02'];
        yield '1M' => ['1M', '2026-11-02', '2026-12-02'];
        yield '3M' => ['3M', '2026-09-02', '2026-12-02'];
        yield '1Y' => ['1Y', '2025-12-02', '2026-12-02'];
    }

    #[DataProvider('periods')]
    public function testThePeriodEndsTodayInFrankfurt(string $period, string $firstDay, string $lastDay): void
    {
        $this->handler('2026-12-02 12:00')(new GetPairHistory('EUR', 'USD', $period));

        self::assertSame([['base' => 'EUR', 'quote' => 'USD', 'firstDay' => $firstDay, 'lastDay' => $lastDay]], $this->provider->calls);
    }

    public function testTodayIsTheDayInFrankfurtNotInUtc(): void
    {
        // 23:30 UTC le 1er décembre : déjà le 2 décembre à Francfort (UTC+1)
        $handler = new GetPairHistoryHandler($this->provider, new FrozenClock(new \DateTimeImmutable('2026-12-01 23:30', new \DateTimeZone('UTC'))));

        $handler(new GetPairHistory('EUR', 'USD', '1W'));

        self::assertSame('2026-12-02', $this->provider->calls[0]['lastDay']);
    }

    /**
     * @return iterable<string, array{GetPairHistory, array<string, string>}>
     */
    public static function invalidQueries(): iterable
    {
        yield 'période hors de la liste' => [
            new GetPairHistory('EUR', 'USD', '5Y'),
            ['period' => '"5Y" is not a supported period (expected one of 1W, 1M, 3M, 1Y).'],
        ];
        yield 'période absente' => [
            new GetPairHistory('EUR', 'USD', ''),
            ['period' => '"" is not a supported period (expected one of 1W, 1M, 3M, 1Y).'],
        ];
        yield 'devise de base inconnue' => [
            new GetPairHistory('XYZ', 'USD', '1M'),
            ['from' => '"XYZ" is not a current ISO 4217 currency code (three uppercase letters, e.g. "EUR").'],
        ];
        yield 'devise de cotation en minuscules' => [
            new GetPairHistory('EUR', 'usd', '1M'),
            ['to' => '"usd" is not a current ISO 4217 currency code (three uppercase letters, e.g. "EUR").'],
        ];
        yield 'deux fois la même devise' => [
            new GetPairHistory('EUR', 'EUR', '1M'),
            ['to' => 'This value should be different from "from" (EUR).'],
        ];
        yield 'tout refusé' => [
            new GetPairHistory('FRF', 'XYZ', '1D'),
            [
                'from' => '"FRF" is not a current ISO 4217 currency code (three uppercase letters, e.g. "EUR").',
                'to' => '"XYZ" is not a current ISO 4217 currency code (three uppercase letters, e.g. "EUR").',
                'period' => '"1D" is not a supported period (expected one of 1W, 1M, 3M, 1Y).',
            ],
        ];
    }

    /**
     * @param array<string, string> $expected
     */
    #[DataProvider('invalidQueries')]
    public function testRefusesEachInvalidParameterWithoutAskingForRates(GetPairHistory $query, array $expected): void
    {
        try {
            $this->handler('2026-12-02 12:00')($query);
            self::fail('The query should be refused.');
        } catch (InvalidPairHistoryQuery $exception) {
            self::assertSame($expected, $exception->errors());
        }

        self::assertSame([], $this->provider->calls);
    }

    /**
     * @return iterable<string, array{ExchangeRateUnavailable}>
     */
    public static function failures(): iterable
    {
        yield 'source indisponible' => [ExchangeRateUnavailable::forPair(Currency::of('EUR'), Currency::of('USD'))];
        yield 'paire non cotée' => [UnsupportedCurrency::forPair(Currency::of('EUR'), Currency::of('USD'))];
    }

    #[DataProvider('failures')]
    public function testFailureOfTheSourceIsRethrownAsIs(ExchangeRateUnavailable $failure): void
    {
        $this->provider->failWith($failure);

        $this->expectExceptionObject($failure);

        $this->handler('2026-12-02 12:00')(new GetPairHistory('EUR', 'USD', '1M'));
    }

    /**
     * @param string $now heure de Francfort
     */
    private function handler(string $now): GetPairHistoryHandler
    {
        return new GetPairHistoryHandler($this->provider, self::clock($now));
    }

    private static function clock(string $now): FrozenClock
    {
        return new FrozenClock(new \DateTimeImmutable($now, new \DateTimeZone('Europe/Berlin')));
    }

    private static function eurUsd(string $rate, string $date): ExchangeRate
    {
        return ExchangeRate::of(Currency::of('EUR'), Currency::of('USD'), $rate, self::day($date));
    }

    private static function day(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date, new \DateTimeZone('UTC'));
    }
}
