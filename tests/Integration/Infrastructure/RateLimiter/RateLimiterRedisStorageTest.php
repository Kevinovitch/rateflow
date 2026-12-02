<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\RateLimiter;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\HttpFoundation\RateLimiter\PeekableRequestRateLimiterInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

/**
 * Compteurs de la limitation de débit (RFL-19, docs/adr/0017-limitation-de-debit.md) dans le vrai
 * Redis (REDIS_URL) : ce que voit une tâche ECS, une autre le voit aussi. Chaque test démarre deux
 * conteneurs successifs, comme deux processus ; le pool cache.rate_limiter, dont l'espace de noms
 * dépend de l'environnement, est vidé avant et après chaque test.
 */
final class RateLimiterRedisStorageTest extends KernelTestCase
{
    private const string POOL = 'cache.rate_limiter';
    private const string USER_KEY = 'rate-limiter-integration-test';

    protected function setUp(): void
    {
        self::pool()->clear();
    }

    protected function tearDown(): void
    {
        self::pool()->clear();

        parent::tearDown();
    }

    public function testCountersPoolIsBackedByRedis(): void
    {
        self::assertInstanceOf(RedisAdapter::class, self::pool());
    }

    public function testConversionCounterIsStoredInRedisAndSharedBetweenContainers(): void
    {
        $first = self::conversionsLimiter()->create(self::USER_KEY)->consume();
        self::assertTrue($first->isAccepted());

        // Entrée du limiteur conversions pour cette clé (CacheStorage : sha1 de l'identifiant), avec expiration
        $redis = RedisAdapter::createConnection(self::redisUrl());
        self::assertInstanceOf(\Redis::class, $redis);
        $keys = $redis->keys('*:' . sha1('conversions-' . self::USER_KEY));
        self::assertIsArray($keys);
        self::assertCount(1, $keys);
        $ttl = $redis->ttl($keys[0]);
        self::assertIsInt($ttl);
        self::assertGreaterThan(0, $ttl);

        // Nouveau conteneur, nouvelle connexion : le compteur est relu dans Redis
        self::ensureKernelShutdown();
        $second = self::conversionsLimiter()->create(self::USER_KEY)->consume();

        self::assertSame($first->getRemainingTokens() - 1, $second->getRemainingTokens());
    }

    public function testLoginCounterIsStoredInTheRedisPool(): void
    {
        $limiter = self::loginLimiter();
        $untouched = $limiter->peek(self::loginRequest())->getRemainingTokens();
        $limiter->consume(self::loginRequest());

        self::ensureKernelShutdown();
        self::assertSame($untouched - 1, self::loginLimiter()->peek(self::loginRequest())->getRemainingTokens());

        // Pool Redis vidé : l'échec est oublié, il n'était donc stocké nulle part ailleurs
        self::pool()->clear();
        self::assertSame($untouched, self::loginLimiter()->peek(self::loginRequest())->getRemainingTokens());
    }

    private static function pool(): CacheItemPoolInterface
    {
        return self::getContainer()->get(self::POOL);
    }

    private static function conversionsLimiter(): RateLimiterFactoryInterface
    {
        return self::getContainer()->get('limiter.conversions');
    }

    /**
     * Limiteur du login_throttling du firewall api (adresse + IP, et IP seule).
     */
    private static function loginLimiter(): PeekableRequestRateLimiterInterface
    {
        return self::getContainer()->get('security.login_throttling.api.limiter');
    }

    private static function loginRequest(): Request
    {
        $request = Request::create('/api/v1/login', 'POST', server: ['REMOTE_ADDR' => '192.0.2.10']);
        $request->attributes->set(SecurityRequestAttributes::LAST_USERNAME, 'alice@example.com');

        return $request;
    }

    private static function redisUrl(): string
    {
        $url = $_SERVER['REDIS_URL'] ?? $_ENV['REDIS_URL'] ?? null;
        self::assertIsString($url);

        return $url;
    }
}
