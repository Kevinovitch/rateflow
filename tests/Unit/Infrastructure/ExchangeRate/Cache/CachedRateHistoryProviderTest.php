<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\ExchangeRate\Cache;

use App\Domain\Money\Currency;
use App\Domain\Money\Exception\ExchangeRateUnavailable;
use App\Domain\Money\Exception\UnsupportedCurrency;
use App\Domain\Money\ExchangeRate;
use App\Infrastructure\ExchangeRate\Cache\CachedRateHistoryProvider;
use App\Tests\Double\SpyRateHistoryProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

/**
 * Le cache (ArrayAdapter) suit une horloge figée (MockClock) : l'avancer fait expirer les entrées
 * comme le temps réel le ferait dans Redis.
 */
final class CachedRateHistoryProviderTest extends TestCase
{
    private MockClock $clock;
    private ArrayAdapter $cache;
    private SpyRateHistoryProvider $inner;
    private CachedRateHistoryProvider $provider;

    protected function setUp(): void
    {
        $this->clock = new MockClock(new \DateTimeImmutable('2026-12-02 10:00', new \DateTimeZone('UTC')));
        $this->cache = new ArrayAdapter(clock: $this->clock);
        $this->inner = new SpyRateHistoryProvider(
            self::rate('EUR', 'USD', '1.0907', '2026-12-01'),
            self::rate('EUR', 'USD', '1.0856', '2026-12-02'),
            self::rate('IDR', 'EUR', '0.000049935', '2026-12-01'),
        );
        $this->provider = new CachedRateHistoryProvider($this->inner, $this->cache);
    }

    public function testCachedSeriesIsServedWithoutCallingTheProvider(): void
    {
        $first = $this->eurUsd();
        $second = $this->eurUsd();

        self::assertSame(1, $this->inner->callCount());
        self::assertEquals($first, $second);
        self::assertSame(['1.0907', '1.0856'], array_map(static fn(ExchangeRate $rate): string => $rate->rate(), $second));
        self::assertEquals(new \DateTimeImmutable('2026-12-01', new \DateTimeZone('UTC')), $second[0]->date());
    }

    public function testSeriesExpiresAfterOneHour(): void
    {
        $this->eurUsd();

        $this->clock->sleep(CachedRateHistoryProvider::SERIES_TTL_SECONDS - 1);
        $this->eurUsd();
        self::assertSame(1, $this->inner->callCount());

        $this->clock->sleep(1);
        $this->eurUsd();
        self::assertSame(2, $this->inner->callCount());
    }

    public function testCachedSeriesIsServedWhileTheProviderIsDown(): void
    {
        $this->eurUsd();
        $this->inner->failWith(ExchangeRateUnavailable::forPair(Currency::of('EUR'), Currency::of('USD')));

        self::assertCount(2, $this->eurUsd());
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
    public function testWithoutCachedSeriesTheFailureIsRethrownAndNothingIsWritten(ExchangeRateUnavailable $failure): void
    {
        $this->inner->failWith($failure);

        try {
            $this->eurUsd();
            self::fail('The failure should be rethrown.');
        } catch (ExchangeRateUnavailable $exception) {
            self::assertSame($failure, $exception);
        }

        self::assertFalse($this->cache->getItem('history.EUR.USD.2026-11-25.2026-12-02')->isHit());
    }

    public function testNoFallbackOnceTheSeriesHasExpired(): void
    {
        $this->eurUsd();
        $this->clock->sleep(CachedRateHistoryProvider::SERIES_TTL_SECONDS);
        $failure = ExchangeRateUnavailable::forPair(Currency::of('EUR'), Currency::of('USD'));
        $this->inner->failWith($failure);

        $this->expectExceptionObject($failure);

        $this->eurUsd();
    }

    public function testEachPairAndPeriodHasItsOwnEntry(): void
    {
        $this->eurUsd();
        $this->provider->ratesBetween(Currency::of('EUR'), Currency::of('USD'), self::day('2026-12-01'), self::day('2026-12-02'));
        $this->provider->ratesBetween(Currency::of('IDR'), Currency::of('EUR'), self::day('2026-11-25'), self::day('2026-12-02'));

        self::assertSame(3, $this->inner->callCount());
        self::assertSame(
            ['history.EUR.USD.2026-11-25.2026-12-02', 'history.EUR.USD.2026-12-01.2026-12-02', 'history.IDR.EUR.2026-11-25.2026-12-02'],
            self::sortedKeys($this->cache->getValues()),
        );
    }

    public function testStoresOnlyStringsAndKeepsTheRateExact(): void
    {
        $this->provider->ratesBetween(Currency::of('IDR'), Currency::of('EUR'), self::day('2026-11-25'), self::day('2026-12-02'));

        $stored = $this->cache->getItem('history.IDR.EUR.2026-11-25.2026-12-02')->get();
        self::assertSame(['base' => 'IDR', 'quote' => 'EUR', 'rates' => [['date' => '2026-12-01', 'rate' => '0.000049935']]], $stored);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unreadableEntries(): iterable
    {
        yield 'pas un tableau' => ['1.0907'];
        yield 'autre paire' => [['base' => 'EUR', 'quote' => 'GBP', 'rates' => [['date' => '2026-12-01', 'rate' => '0.85']]]];
        yield 'série vide' => [['base' => 'EUR', 'quote' => 'USD', 'rates' => []]];
        yield 'taux en float' => [['base' => 'EUR', 'quote' => 'USD', 'rates' => [['date' => '2026-12-01', 'rate' => 1.0907]]]];
        yield 'date invalide' => [['base' => 'EUR', 'quote' => 'USD', 'rates' => [['date' => '2026-02-30', 'rate' => '1.0907']]]];
        yield 'taux refusé par le domaine' => [['base' => 'EUR', 'quote' => 'USD', 'rates' => [['date' => '2026-12-01', 'rate' => '-1']]]];
        yield 'entrée qui n\'est pas un tableau' => [['base' => 'EUR', 'quote' => 'USD', 'rates' => ['2026-12-01']]];
    }

    #[DataProvider('unreadableEntries')]
    public function testUnreadableEntryIsTreatedAsMissing(mixed $value): void
    {
        $this->cache->save($this->cache->getItem('history.EUR.USD.2026-11-25.2026-12-02')->set($value));

        $rates = $this->eurUsd();

        self::assertSame(1, $this->inner->callCount());
        self::assertSame('1.0907', $rates[0]->rate());
    }

    public function testSameCurrencyIsPassedThroughWithoutCaching(): void
    {
        try {
            $this->provider->ratesBetween(Currency::of('EUR'), Currency::of('EUR'), self::day('2026-11-25'), self::day('2026-12-02'));
            self::fail('No rate exists between two identical currencies.');
        } catch (ExchangeRateUnavailable) {
        }

        self::assertSame(1, $this->inner->callCount());
        self::assertSame([], $this->cache->getValues());
    }

    public function testDoesNotTouchTheEntriesOfTheDailyRates(): void
    {
        $this->cache->save($this->cache->getItem('fresh.EUR.USD')->set('daily'));
        $this->cache->save($this->cache->getItem('last_known.EUR.USD')->set('daily'));

        $this->eurUsd();

        self::assertSame('daily', $this->cache->getItem('fresh.EUR.USD')->get());
        self::assertSame('daily', $this->cache->getItem('last_known.EUR.USD')->get());
    }

    /**
     * @return list<ExchangeRate>
     */
    private function eurUsd(): array
    {
        return $this->provider->ratesBetween(Currency::of('EUR'), Currency::of('USD'), self::day('2026-11-25'), self::day('2026-12-02'));
    }

    /**
     * @param array<mixed> $values
     *
     * @return list<string>
     */
    private static function sortedKeys(array $values): array
    {
        $keys = array_map(strval(...), array_keys($values));
        sort($keys);

        return $keys;
    }

    private static function rate(string $base, string $quote, string $rate, string $date): ExchangeRate
    {
        return ExchangeRate::of(Currency::of($base), Currency::of($quote), $rate, self::day($date));
    }

    private static function day(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date, new \DateTimeZone('UTC'));
    }
}
