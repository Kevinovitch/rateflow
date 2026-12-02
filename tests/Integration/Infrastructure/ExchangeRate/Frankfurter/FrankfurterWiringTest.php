<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\ExchangeRate\Frankfurter;

use App\Domain\Money\Currency;
use App\Domain\Money\ExchangeRateProvider;
use App\Domain\Money\RateHistoryProvider;
use App\Infrastructure\ExchangeRate\Cache\CachedExchangeRateProvider;
use App\Infrastructure\ExchangeRate\Cache\CachedRateHistoryProvider;
use App\Tests\Double\HttpResponses;
use App\Tests\Integration\KernelServices;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Câblage réel du conteneur : le port résout vers le cache (RFL-12), qui décore l'adaptateur,
 * qui passe par frankfurter.client (URL de base, délais, en-tête Accept). Les réponses viennent
 * de HttpResponses : aucun appel réseau. Le pool est vidé pour que la requête parte.
 */
final class FrankfurterWiringTest extends TestCase
{
    protected function setUp(): void
    {
        KernelServices::cachePool('cache.exchange_rates')->clear();
    }

    protected function tearDown(): void
    {
        KernelServices::cachePool('cache.exchange_rates')->clear();
        KernelServices::shutdown();
    }

    public function testPortIsWiredToFrankfurterThroughTheScopedClient(): void
    {
        $responses = KernelServices::get(HttpResponses::class);
        $responses->respondWith(new MockResponse('{"date":"2026-12-01","base":"EUR","quote":"USD","rate":1.0907}'));

        $provider = KernelServices::get(ExchangeRateProvider::class);
        $rate = $provider->rateFor(Currency::of('EUR'), Currency::of('USD'));

        self::assertInstanceOf(CachedExchangeRateProvider::class, $provider);
        self::assertSame('1.0907', $rate->rate());

        self::assertCount(1, $responses->requests);
        $request = $responses->requests[0];
        self::assertSame('GET', $request['method']);
        // FRANKFURTER_BASE_URI, valeur par défaut de .env
        self::assertSame('https://api.frankfurter.dev/v2/rate/EUR/USD?providers=ecb', $request['url']);
        self::assertEquals(2, $request['options']['timeout'] ?? null);
        self::assertEquals(5, $request['options']['max_duration'] ?? null);
        $headers = $request['options']['normalized_headers'] ?? null;
        self::assertIsArray($headers);
        self::assertSame(['Accept: application/json'], $headers['accept'] ?? null);
    }

    public function testRateHistoryPortIsWiredToFrankfurterThroughTheCacheAndTheScopedClient(): void
    {
        $responses = KernelServices::get(HttpResponses::class);
        $responses->respondWith(new MockResponse('[{"date":"2026-12-01","base":"EUR","quote":"USD","rate":1.0907}]'));

        $provider = KernelServices::get(RateHistoryProvider::class);
        $day = new \DateTimeImmutable('2026-12-01', new \DateTimeZone('UTC'));
        $rates = $provider->ratesBetween(Currency::of('EUR'), Currency::of('USD'), $day, $day);

        self::assertInstanceOf(CachedRateHistoryProvider::class, $provider);
        self::assertSame('1.0907', $rates[0]->rate());

        self::assertCount(1, $responses->requests);
        self::assertSame('https://api.frankfurter.dev/v2/rates?providers=ecb&base=EUR&quotes=USD&from=2026-12-01&to=2026-12-01', $responses->requests[0]['url']);
        self::assertEquals(5, $responses->requests[0]['options']['max_duration'] ?? null);

        // Servie par Redis au second appel
        $provider->ratesBetween(Currency::of('EUR'), Currency::of('USD'), $day, $day);
        self::assertCount(1, KernelServices::get(HttpResponses::class)->requests);
    }
}
