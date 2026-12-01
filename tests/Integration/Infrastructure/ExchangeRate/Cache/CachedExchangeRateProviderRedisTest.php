<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\ExchangeRate\Cache;

use App\Domain\Money\Currency;
use App\Domain\Money\Exception\ExchangeRateUnavailable;
use App\Domain\Money\ExchangeRate;
use App\Domain\Money\ExchangeRateProvider;
use App\Infrastructure\ExchangeRate\Cache\CachedExchangeRateProvider;
use App\Tests\Double\FrozenClock;
use App\Tests\Double\HttpResponses;
use App\Tests\Double\SpyExchangeRateProvider;
use App\Tests\Integration\KernelServices;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Pool cache.exchange_rates sur le vrai Redis (REDIS_URL). Son espace de noms dépend de
 * l'environnement : vidé avant et après chaque test, il ne touche pas aux clés de dev.
 */
final class CachedExchangeRateProviderRedisTest extends TestCase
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

    public function testDedicatedPoolIsBackedByRedis(): void
    {
        self::assertInstanceOf(RedisAdapter::class, KernelServices::cachePool(self::POOL));
    }

    public function testRateWithTwelveDecimalsSurvivesTheRoundTripThroughRedis(): void
    {
        $responses = KernelServices::get(HttpResponses::class);
        $responses->respondWith(new MockResponse('{"amount":1.0,"base":"IDR","date":"2026-11-27","rates":{"EUR":0.000049935123}}'));

        $written = KernelServices::get(ExchangeRateProvider::class)->rateFor(Currency::of('IDR'), Currency::of('EUR'));
        self::assertCount(1, $responses->requests);

        // Nouveau conteneur, sans réponse HTTP préparée : seul Redis peut fournir le taux
        KernelServices::shutdown();
        $read = KernelServices::get(ExchangeRateProvider::class)->rateFor(Currency::of('IDR'), Currency::of('EUR'));

        self::assertSame([], KernelServices::get(HttpResponses::class)->requests);
        self::assertSame('0.000049935123', $written->rate());
        self::assertSame($written->rate(), $read->rate());
        self::assertSame('IDR', $read->base()->code());
        self::assertSame('EUR', $read->quote()->code());
        self::assertEquals($written->date(), $read->date());
        self::assertSame($written->date()->format('Y-m-d\TH:i:s.u e'), $read->date()->format('Y-m-d\TH:i:s.u e'));
    }

    public function testLastKnownRateIsServedFromRedisWhenTheProviderIsDown(): void
    {
        $inner = new SpyExchangeRateProvider(ExchangeRate::of(Currency::of('EUR'), Currency::of('USD'), '1.084212345678', new \DateTimeImmutable('2026-11-27', new \DateTimeZone('UTC'))));
        // Récupéré à 16:29:59 (Berlin) : l'entrée « frais » n'a qu'une seconde à vivre dans Redis
        $clock = new FrozenClock(new \DateTimeImmutable('today 16:29:59', new \DateTimeZone('Europe/Berlin')));
        $provider = new CachedExchangeRateProvider($inner, KernelServices::cachePool(self::POOL), $clock);
        $provider->rateFor(Currency::of('EUR'), Currency::of('USD'));

        usleep(1_100_000);
        $inner->failWith(ExchangeRateUnavailable::forPair(Currency::of('EUR'), Currency::of('USD')));
        $rate = $provider->rateFor(Currency::of('EUR'), Currency::of('USD'));

        self::assertSame(2, $inner->calls);
        self::assertSame('1.084212345678', $rate->rate());
        self::assertEquals(new \DateTimeImmutable('2026-11-27', new \DateTimeZone('UTC')), $rate->date());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreachableRedis(): iterable
    {
        yield 'connexion refusée' => ['redis://127.0.0.1:1'];
        // Adresse non routable (RFC 5737) : ni réponse ni refus, seul le délai de connexion l'arrête
        yield 'aucune réponse' => ['redis://192.0.2.1:6379'];
    }

    /**
     * Même connexion que le pool configuré (options app.exchange_rates.redis_options), vers un Redis en panne.
     */
    #[DataProvider('unreachableRedis')]
    public function testRedisOutageDoesNotPreventFetchingARate(string $dsn): void
    {
        $inner = new SpyExchangeRateProvider(ExchangeRate::of(Currency::of('EUR'), Currency::of('USD'), '1.0842', new \DateTimeImmutable('2026-11-27')));
        $provider = new CachedExchangeRateProvider($inner, self::poolOn($dsn), new FrozenClock(new \DateTimeImmutable()));

        $start = hrtime(true);
        $rate = $provider->rateFor(Currency::of('EUR'), Currency::of('USD'));
        $elapsed = (hrtime(true) - $start) / 1e9;

        self::assertSame('1.0842', $rate->rate());
        self::assertSame(1, $inner->calls);
        // Délai de 0,5 s par tentative de connexion : une à la lecture, jusqu'à trois à l'écriture
        self::assertLessThan(2.5, $elapsed);
    }

    #[DataProvider('unreachableRedis')]
    public function testRedisOutageWhileTheProviderIsDownRethrowsTheOriginalException(string $dsn): void
    {
        $failure = ExchangeRateUnavailable::forPair(Currency::of('EUR'), Currency::of('USD'));
        $inner = new SpyExchangeRateProvider();
        $inner->failWith($failure);
        $provider = new CachedExchangeRateProvider($inner, self::poolOn($dsn), new FrozenClock(new \DateTimeImmutable()));

        $this->expectExceptionObject($failure);

        $provider->rateFor(Currency::of('EUR'), Currency::of('USD'));
    }

    private static function poolOn(string $dsn): RedisAdapter
    {
        $options = KernelServices::parameter('app.exchange_rates.redis_options');
        self::assertIsArray($options);

        return new RedisAdapter(RedisAdapter::createConnection($dsn, $options));
    }
}
