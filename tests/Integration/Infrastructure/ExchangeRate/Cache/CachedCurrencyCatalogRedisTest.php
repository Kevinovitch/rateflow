<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\ExchangeRate\Cache;

use App\Domain\Money\Currency;
use App\Domain\Money\CurrencyCatalog;
use App\Domain\Money\Exception\CurrencyCatalogUnavailable;
use App\Domain\Money\NamedCurrency;
use App\Infrastructure\ExchangeRate\Cache\CachedCurrencyCatalog;
use App\Tests\Double\HttpResponses;
use App\Tests\Double\SpyCurrencyCatalog;
use App\Tests\Integration\KernelServices;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Liste des devises dans le pool cache.exchange_rates, sur le vrai Redis (REDIS_URL), et câblage
 * réel du port. Le pool est vidé avant et après chaque test ; aucun appel réseau (HttpResponses).
 */
final class CachedCurrencyCatalogRedisTest extends TestCase
{
    private const string POOL = 'cache.exchange_rates';

    protected function setUp(): void
    {
        KernelServices::cachePool(self::POOL)->clear();
    }

    protected function tearDown(): void
    {
        KernelServices::cachePool(self::POOL)->clear();
        KernelServices::shutdown();
    }

    public function testPortIsWiredToFrankfurterThroughTheCacheAndTheScopedClient(): void
    {
        $responses = KernelServices::get(HttpResponses::class);
        $responses->respondWith(new MockResponse('[{"iso_code":"EUR","iso_numeric":null,"name":"Euro","symbol":"EUR","type":"currency","start_date":"1999-01-04","end_date":"2026-12-01"},{"iso_code":"ISK","iso_numeric":null,"name":"Icelandic Króna","symbol":"ISK","type":"currency","start_date":"1999-01-04","end_date":"2026-12-01"}]'));

        $catalog = KernelServices::get(CurrencyCatalog::class);
        $currencies = $catalog->currencies();

        self::assertInstanceOf(CachedCurrencyCatalog::class, $catalog);
        self::assertCount(2, $currencies);
        self::assertCount(1, $responses->requests);
        $request = $responses->requests[0];
        self::assertSame('GET', $request['method']);
        // FRANKFURTER_BASE_URI, valeur par défaut de .env
        self::assertSame('https://api.frankfurter.dev/v2/currencies?providers=ecb', $request['url']);
        self::assertEquals(2, $request['options']['timeout'] ?? null);
        self::assertEquals(5, $request['options']['max_duration'] ?? null);
    }

    public function testListSurvivesTheRoundTripThroughRedis(): void
    {
        KernelServices::get(HttpResponses::class)->respondWith(new MockResponse('[{"iso_code":"EUR","iso_numeric":null,"name":"Euro","symbol":"EUR","type":"currency","start_date":"1999-01-04","end_date":"2026-12-01"},{"iso_code":"ISK","iso_numeric":null,"name":"Icelandic Króna","symbol":"ISK","type":"currency","start_date":"1999-01-04","end_date":"2026-12-01"},{"iso_code":"PLN","iso_numeric":null,"name":"Polish Złoty","symbol":"PLN","type":"currency","start_date":"1999-01-04","end_date":"2026-12-01"}]'));
        $written = KernelServices::get(CurrencyCatalog::class)->currencies();

        // Nouveau conteneur, sans réponse HTTP préparée : seul Redis peut fournir la liste
        KernelServices::shutdown();
        $read = KernelServices::get(CurrencyCatalog::class)->currencies();

        self::assertSame([], KernelServices::get(HttpResponses::class)->requests);
        self::assertSame(self::byCode($written), self::byCode($read));
        self::assertSame(['EUR' => 'Euro', 'ISK' => 'Icelandic Króna', 'PLN' => 'Polish Złoty'], self::byCode($read));
    }

    public function testLastKnownListIsServedFromRedisWhenTheCatalogIsDown(): void
    {
        $pool = KernelServices::cachePool(self::POOL);
        self::assertInstanceOf(RedisAdapter::class, $pool);
        $inner = new SpyCurrencyCatalog(NamedCurrency::of(Currency::of('EUR'), 'Euro'));
        (new CachedCurrencyCatalog($inner, $pool))->currencies();

        // Entrée « fraîche » expirée : seule reste la dernière liste connue
        $pool->deleteItem('currencies.fresh');
        $inner->failWith(CurrencyCatalogUnavailable::because());
        $currencies = (new CachedCurrencyCatalog($inner, $pool))->currencies();

        self::assertSame(2, $inner->calls);
        self::assertSame(['EUR' => 'Euro'], self::byCode($currencies));
    }

    public function testRedisOutageDoesNotPreventListingCurrencies(): void
    {
        $options = KernelServices::parameter('app.exchange_rates.redis_options');
        self::assertIsArray($options);
        $inner = new SpyCurrencyCatalog(NamedCurrency::of(Currency::of('EUR'), 'Euro'));
        $catalog = new CachedCurrencyCatalog($inner, new RedisAdapter(RedisAdapter::createConnection('redis://127.0.0.1:1', $options)));

        self::assertSame(['EUR' => 'Euro'], self::byCode($catalog->currencies()));
        self::assertSame(1, $inner->calls);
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
