<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\ExchangeRate\Cache;

use App\Application\Clock\Clock;
use App\Domain\Money\Currency;
use App\Domain\Money\Exception\ExchangeRateUnavailable;
use App\Domain\Money\Exception\UnsupportedCurrency;
use App\Domain\Money\ExchangeRate;
use App\Infrastructure\ExchangeRate\Cache\CachedExchangeRateProvider;
use App\Tests\Double\SpyExchangeRateProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

/**
 * Le cache (ArrayAdapter) et le décorateur partagent la même horloge figée (MockClock) :
 * avancer l'horloge fait expirer les entrées comme le temps réel le ferait dans Redis.
 * L'horloge est à l'heure de Berlin : MockClock::modify() reçoit des heures de Berlin
 * (DateTimeImmutable::modify() ignore un fuseau écrit dans la chaîne).
 */
final class CachedExchangeRateProviderTest extends TestCase
{
    private const string BERLIN = 'Europe/Berlin';

    private MockClock $clock;
    private ArrayAdapter $cache;
    private SpyExchangeRateProvider $inner;
    private CachedExchangeRateProvider $provider;

    protected function setUp(): void
    {
        $this->clock = new MockClock(new \DateTimeImmutable('2026-11-27 10:00', new \DateTimeZone(self::BERLIN)));
        $this->cache = new ArrayAdapter(clock: $this->clock);
        $this->inner = new SpyExchangeRateProvider(self::eurUsd('1.0842', '2026-11-27'));

        $clock = $this->clock;
        $this->provider = new CachedExchangeRateProvider($this->inner, $this->cache, new class ($clock) implements Clock {
            public function __construct(private readonly MockClock $clock) {}

            public function now(): \DateTimeImmutable
            {
                return $this->clock->now();
            }
        });
    }

    public function testCachedRateIsServedWithoutCallingTheProvider(): void
    {
        $this->provider->rateFor(Currency::of('EUR'), Currency::of('USD'));
        $rate = $this->provider->rateFor(Currency::of('EUR'), Currency::of('USD'));

        self::assertSame(1, $this->inner->calls);
        self::assertSame('1.0842', $rate->rate());
        self::assertEquals(new \DateTimeImmutable('2026-11-27', new \DateTimeZone('UTC')), $rate->date());
    }

    public function testCachedRateIsServedEvenWhileTheProviderIsDown(): void
    {
        $this->provider->rateFor(Currency::of('EUR'), Currency::of('USD'));
        $this->inner->failWith(ExchangeRateUnavailable::forPair(Currency::of('EUR'), Currency::of('USD')));

        self::assertSame('1.0842', $this->provider->rateFor(Currency::of('EUR'), Currency::of('USD'))->rate());
        self::assertSame(1, $this->inner->calls);
    }

    public function testEachPairHasItsOwnEntry(): void
    {
        $this->inner->add(self::rate('EUR', 'GBP', '0.8321', '2026-11-27'));

        $this->provider->rateFor(Currency::of('EUR'), Currency::of('USD'));
        $rate = $this->provider->rateFor(Currency::of('EUR'), Currency::of('GBP'));

        self::assertSame(2, $this->inner->calls);
        self::assertSame('GBP', $rate->quote()->code());
        self::assertSame('0.8321', $rate->rate());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function publicationTimes(): iterable
    {
        yield 'avant 16:30 : expire le jour même' => ['2026-11-27 10:00', '2026-11-27 16:29:59', '2026-11-27 16:30:00'];
        yield 'après 16:30 : expire le lendemain' => ['2026-11-27 17:00', '2026-11-28 16:29:59', '2026-11-28 16:30:00'];
        yield 'à 16:30 pile : expire le lendemain' => ['2026-11-27 16:30', '2026-11-28 16:29:59', '2026-11-28 16:30:00'];
        // Passage à l'heure d'hiver la nuit précédente : 16:30 à Berlin reste 15:30 UTC
        yield 'changement d\'heure' => ['2026-10-24 17:00', '2026-10-25 16:29:59', '2026-10-25 16:30:00'];
    }

    #[DataProvider('publicationTimes')]
    public function testFreshEntryExpiresAtTheNextEcbPublication(string $fetchedAt, string $stillFreshAt, string $expiredAt): void
    {
        $this->clock->modify($fetchedAt);
        $this->provider->rateFor(Currency::of('EUR'), Currency::of('USD'));

        $this->clock->modify($stillFreshAt);
        $this->provider->rateFor(Currency::of('EUR'), Currency::of('USD'));
        self::assertSame(1, $this->inner->calls);

        $this->clock->modify($expiredAt);
        $this->provider->rateFor(Currency::of('EUR'), Currency::of('USD'));
        self::assertSame(2, $this->inner->calls);
    }

    public function testNewRateReplacesTheCachedOneAfterThePublication(): void
    {
        $this->provider->rateFor(Currency::of('EUR'), Currency::of('USD'));
        $this->inner->add(self::eurUsd('1.0907', '2026-11-28'));
        $this->clock->modify('2026-11-28 16:30');

        $rate = $this->provider->rateFor(Currency::of('EUR'), Currency::of('USD'));

        self::assertSame('1.0907', $rate->rate());
        self::assertEquals(new \DateTimeImmutable('2026-11-28', new \DateTimeZone('UTC')), $rate->date());
    }

    public function testFallsBackToLastKnownRateWithItsOriginalDateWhenTheProviderIsDown(): void
    {
        $this->inner->add(self::eurUsd('1.084212345678', '2026-11-27'));
        $this->provider->rateFor(Currency::of('EUR'), Currency::of('USD'));

        $this->clock->modify('2026-11-30 09:00');
        $this->inner->failWith(ExchangeRateUnavailable::forPair(Currency::of('EUR'), Currency::of('USD'), new \RuntimeException('timeout')));

        $rate = $this->provider->rateFor(Currency::of('EUR'), Currency::of('USD'));

        self::assertSame(2, $this->inner->calls);
        self::assertSame('EUR', $rate->base()->code());
        self::assertSame('USD', $rate->quote()->code());
        self::assertSame('1.084212345678', $rate->rate());
        self::assertEquals(new \DateTimeImmutable('2026-11-27', new \DateTimeZone('UTC')), $rate->date());
        self::assertSame('2026-11-27T00:00:00+00:00', $rate->date()->format(\DATE_ATOM));
    }

    public function testFallbackDoesNotRefreshTheLastKnownRate(): void
    {
        $this->provider->rateFor(Currency::of('EUR'), Currency::of('USD'));
        $this->inner->failWith(ExchangeRateUnavailable::forPair(Currency::of('EUR'), Currency::of('USD')));

        // Servi en repli le 6e jour : n'en prolonge pas la conservation
        $this->clock->modify('2026-12-03 10:00');
        $this->provider->rateFor(Currency::of('EUR'), Currency::of('USD'));

        $this->clock->modify('2026-12-04 10:00:01');
        $this->expectException(ExchangeRateUnavailable::class);
        $this->provider->rateFor(Currency::of('EUR'), Currency::of('USD'));
    }

    public function testLastKnownRateIsKeptSevenDays(): void
    {
        $this->provider->rateFor(Currency::of('EUR'), Currency::of('USD'));
        $failure = ExchangeRateUnavailable::forPair(Currency::of('EUR'), Currency::of('USD'));
        $this->inner->failWith($failure);

        $this->clock->modify('2026-12-04 09:59:59');
        self::assertSame('1.0842', $this->provider->rateFor(Currency::of('EUR'), Currency::of('USD'))->rate());

        $this->clock->modify('2026-12-04 10:00');
        try {
            $this->provider->rateFor(Currency::of('EUR'), Currency::of('USD'));
            self::fail('The last known rate should have expired after 7 days.');
        } catch (ExchangeRateUnavailable $exception) {
            self::assertSame($failure, $exception);
        }
    }

    public function testRethrowsTheOriginalExceptionWhenTheProviderIsDownAndTheCacheIsEmpty(): void
    {
        $failure = ExchangeRateUnavailable::forPair(Currency::of('EUR'), Currency::of('USD'), new \RuntimeException('timeout'));
        $this->inner->failWith($failure);

        try {
            $this->provider->rateFor(Currency::of('EUR'), Currency::of('USD'));
            self::fail('ExchangeRateUnavailable expected.');
        } catch (ExchangeRateUnavailable $exception) {
            self::assertSame($failure, $exception);
        }

        self::assertSame([], self::storedValues($this->cache));
    }

    public function testUnsupportedCurrencyIsNeverServedFromTheLastKnownRate(): void
    {
        $this->provider->rateFor(Currency::of('EUR'), Currency::of('USD'));
        $this->clock->modify('2026-11-28 09:00');
        $unsupported = UnsupportedCurrency::forPair(Currency::of('EUR'), Currency::of('USD'));
        $this->inner->failWith($unsupported);

        try {
            $this->provider->rateFor(Currency::of('EUR'), Currency::of('USD'));
            self::fail('UnsupportedCurrency expected.');
        } catch (UnsupportedCurrency $exception) {
            self::assertSame($unsupported, $exception);
        }
    }

    public function testUnsupportedCurrencyIsNeverCached(): void
    {
        $unsupported = UnsupportedCurrency::forPair(Currency::of('EUR'), Currency::of('KWD'));
        $this->inner->failWith($unsupported);

        try {
            $this->provider->rateFor(Currency::of('EUR'), Currency::of('KWD'));
            self::fail('UnsupportedCurrency expected.');
        } catch (UnsupportedCurrency $exception) {
            self::assertSame($unsupported, $exception);
        }

        self::assertSame([], self::storedValues($this->cache));

        // Le fournisseur est interrogé de nouveau : rien n'a été retenu
        $this->expectExceptionObject($unsupported);
        try {
            $this->provider->rateFor(Currency::of('EUR'), Currency::of('KWD'));
        } finally {
            self::assertSame(2, $this->inner->calls);
        }
    }

    public function testSameCurrencyIsDelegatedWithoutTouchingTheCache(): void
    {
        try {
            $this->provider->rateFor(Currency::of('EUR'), Currency::of('EUR'));
            self::fail('ExchangeRateUnavailable expected.');
        } catch (ExchangeRateUnavailable) {
        }

        self::assertSame(1, $this->inner->calls);
        self::assertSame([], self::storedValues($this->cache));
    }

    public function testStoresOnlyScalarValues(): void
    {
        $this->inner->add(self::eurUsd('1.084212345678', '2026-11-27'));
        $this->provider->rateFor(Currency::of('EUR'), Currency::of('USD'));

        $values = self::storedValues($this->cache);
        self::assertCount(2, $values);
        foreach ($values as $serialized) {
            self::assertIsString($serialized);
            $value = unserialize($serialized, ['allowed_classes' => false]);
            self::assertSame([
                'base' => 'EUR',
                'quote' => 'USD',
                'rate' => '1.084212345678',
                'date' => '2026-11-27T00:00:00.000000 UTC',
            ], $value);
        }
    }

    public function testUnreadableEntryIsIgnored(): void
    {
        $this->provider->rateFor(Currency::of('EUR'), Currency::of('USD'));

        // Entrée altérée (valeur d'une autre version du code, par exemple) : traitée comme absente
        foreach (array_keys(self::storedValues($this->cache)) as $key) {
            $this->cache->save($this->cache->getItem($key)->set(['base' => 'EUR', 'quote' => 'USD', 'rate' => 1.0842]));
        }

        $this->provider->rateFor(Currency::of('EUR'), Currency::of('USD'));
        self::assertSame(2, $this->inner->calls);
    }

    /**
     * Valeurs enregistrées : ArrayAdapter retient aussi les clés lues absentes, avec null.
     *
     * @return array<string, mixed>
     */
    private static function storedValues(ArrayAdapter $cache): array
    {
        $stored = [];
        foreach ($cache->getValues() as $key => $value) {
            if (null !== $value) {
                $stored[(string) $key] = $value;
            }
        }

        return $stored;
    }

    private static function eurUsd(string $rate, string $date): ExchangeRate
    {
        return self::rate('EUR', 'USD', $rate, $date);
    }

    private static function rate(string $base, string $quote, string $rate, string $date): ExchangeRate
    {
        // Comme l'adaptateur Frankfurter : date du taux à minuit UTC
        return ExchangeRate::of(Currency::of($base), Currency::of($quote), $rate, new \DateTimeImmutable($date, new \DateTimeZone('UTC')));
    }
}
