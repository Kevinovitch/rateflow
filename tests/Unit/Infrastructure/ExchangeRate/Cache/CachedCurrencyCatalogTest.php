<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\ExchangeRate\Cache;

use App\Domain\Money\Currency;
use App\Domain\Money\Exception\CurrencyCatalogUnavailable;
use App\Domain\Money\NamedCurrency;
use App\Infrastructure\ExchangeRate\Cache\CachedCurrencyCatalog;
use App\Tests\Double\SpyCurrencyCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

/**
 * Le cache (ArrayAdapter) suit une horloge figée (MockClock) : l'avancer fait expirer les entrées
 * comme le temps réel le ferait dans Redis.
 */
final class CachedCurrencyCatalogTest extends TestCase
{
    private MockClock $clock;
    private ArrayAdapter $cache;
    private SpyCurrencyCatalog $inner;
    private CachedCurrencyCatalog $catalog;

    protected function setUp(): void
    {
        $this->clock = new MockClock(new \DateTimeImmutable('2026-12-01 10:00', new \DateTimeZone('UTC')));
        $this->cache = new ArrayAdapter(clock: $this->clock);
        $this->inner = new SpyCurrencyCatalog(self::named('EUR', 'Euro'), self::named('USD', 'United States Dollar'));
        $this->catalog = new CachedCurrencyCatalog($this->inner, $this->cache);
    }

    public function testCachedListIsServedWithoutCallingTheCatalog(): void
    {
        $this->catalog->currencies();
        $currencies = $this->catalog->currencies();

        self::assertSame(1, $this->inner->calls);
        self::assertSame(['EUR' => 'Euro', 'USD' => 'United States Dollar'], self::byCode($currencies));
    }

    public function testFreshListExpiresAfter24Hours(): void
    {
        $this->catalog->currencies();
        $this->inner->replaceWith(self::named('GBP', 'British Pound'));

        $this->clock->sleep(CachedCurrencyCatalog::FRESH_TTL_SECONDS - 1);
        self::assertSame(['EUR' => 'Euro', 'USD' => 'United States Dollar'], self::byCode($this->catalog->currencies()));
        self::assertSame(1, $this->inner->calls);

        $this->clock->sleep(1);
        self::assertSame(['GBP' => 'British Pound'], self::byCode($this->catalog->currencies()));
        self::assertSame(2, $this->inner->calls);
    }

    public function testLastKnownListIsServedWhenTheCatalogIsUnavailable(): void
    {
        $this->catalog->currencies();
        $this->clock->sleep(CachedCurrencyCatalog::FRESH_TTL_SECONDS);
        $this->inner->failWith(CurrencyCatalogUnavailable::because());

        $currencies = $this->catalog->currencies();

        self::assertSame(2, $this->inner->calls);
        self::assertSame(['EUR' => 'Euro', 'USD' => 'United States Dollar'], self::byCode($currencies));
    }

    public function testLastKnownListIsKeptSevenDays(): void
    {
        $this->catalog->currencies();
        $failure = CurrencyCatalogUnavailable::because();
        $this->inner->failWith($failure);

        $this->clock->sleep(CachedCurrencyCatalog::LAST_KNOWN_TTL_SECONDS - 1);
        self::assertCount(2, $this->catalog->currencies());

        $this->clock->sleep(1);
        $this->expectExceptionObject($failure);
        $this->catalog->currencies();
    }

    public function testLastKnownListIsRewrittenOnEachSuccess(): void
    {
        $this->catalog->currencies();
        $this->clock->sleep(CachedCurrencyCatalog::FRESH_TTL_SECONDS);
        $this->inner->replaceWith(self::named('JPY', 'Japanese Yen'));
        $this->catalog->currencies();

        $this->clock->sleep(CachedCurrencyCatalog::FRESH_TTL_SECONDS);
        $this->inner->failWith(CurrencyCatalogUnavailable::because());

        self::assertSame(['JPY' => 'Japanese Yen'], self::byCode($this->catalog->currencies()));
    }

    public function testUnavailableCatalogWithoutLastKnownListRethrowsTheOriginalException(): void
    {
        $failure = CurrencyCatalogUnavailable::because(new \RuntimeException('down'));
        $this->inner->failWith($failure);

        try {
            $this->catalog->currencies();
            self::fail('CurrencyCatalogUnavailable was not thrown.');
        } catch (CurrencyCatalogUnavailable $exception) {
            self::assertSame($failure, $exception);
        }

        // Rien n'est écrit après un échec
        self::assertFalse($this->cache->hasItem('currencies.fresh'));
        self::assertFalse($this->cache->hasItem('currencies.last_known'));
    }

    public function testStoresOnlyStrings(): void
    {
        $this->catalog->currencies();

        $values = $this->cache->getValues();
        self::assertCount(2, $values);
        foreach ($values as $value) {
            // ArrayAdapter sérialise les valeurs non scalaires : on relit ce qui a été stocké
            self::assertIsString($value);
            self::assertSame(
                [['code' => 'EUR', 'name' => 'Euro'], ['code' => 'USD', 'name' => 'United States Dollar']],
                unserialize($value, ['allowed_classes' => false]),
            );
        }
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unreadableEntries(): iterable
    {
        yield 'pas un tableau' => ['EUR'];
        yield 'liste vide' => [[]];
        yield 'entrée qui n\'est pas un tableau' => [['EUR']];
        yield 'code manquant' => [[['name' => 'Euro']]];
        yield 'nom qui n\'est pas une chaîne' => [[['code' => 'EUR', 'name' => 1]]];
        yield 'code inconnu' => [[['code' => 'XXZ', 'name' => 'Nope']]];
        yield 'nom vide' => [[['code' => 'EUR', 'name' => ' ']]];
        yield 'une entrée illisible parmi d\'autres' => [[['code' => 'EUR', 'name' => 'Euro'], ['code' => 'FRF', 'name' => 'French Franc']]];
    }

    #[DataProvider('unreadableEntries')]
    public function testUnreadableFreshEntryIsTreatedAsMissing(mixed $stored): void
    {
        $this->cache->save($this->cache->getItem('currencies.fresh')->set($stored));

        $currencies = $this->catalog->currencies();

        self::assertSame(1, $this->inner->calls);
        self::assertSame(['EUR' => 'Euro', 'USD' => 'United States Dollar'], self::byCode($currencies));
    }

    #[DataProvider('unreadableEntries')]
    public function testUnreadableLastKnownEntryIsTreatedAsMissing(mixed $stored): void
    {
        $this->cache->save($this->cache->getItem('currencies.last_known')->set($stored));
        $failure = CurrencyCatalogUnavailable::because();
        $this->inner->failWith($failure);

        $this->expectExceptionObject($failure);

        $this->catalog->currencies();
    }

    private static function named(string $code, string $name): NamedCurrency
    {
        return NamedCurrency::of(Currency::of($code), $name);
    }

    /**
     * @param list<NamedCurrency> $currencies
     *
     * @return array<string, string>
     */
    private static function byCode(array $currencies): array
    {
        $byCode = [];
        foreach ($currencies as $currency) {
            $byCode[$currency->currency()->code()] = $currency->name();
        }

        return $byCode;
    }
}
