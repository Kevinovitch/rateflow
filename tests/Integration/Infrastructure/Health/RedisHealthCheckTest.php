<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Health;

use App\Infrastructure\Health\RedisHealthCheck;
use App\Tests\Double\SpyLogger;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

final class RedisHealthCheckTest extends TestCase
{
    /** Adresse non routable (RFC 5737) : la connexion n'aboutit ni n'est refusée, seul le timeout l'arrête. */
    private const string UNREACHABLE_DSN = 'redis://192.0.2.1:6379';

    public function testReachableRedisIsHealthy(): void
    {
        $logger = new SpyLogger();

        self::assertTrue((new RedisHealthCheck(self::redisUrl(), $logger))->check());
        self::assertSame([], $logger->records);
    }

    public function testUnreachableRedisFailsQuicklyAndLogsTheCause(): void
    {
        $logger = new SpyLogger();
        $check = new RedisHealthCheck(self::UNREACHABLE_DSN, $logger);

        $start = hrtime(true);
        $healthy = $check->check();
        $elapsed = (hrtime(true) - $start) / 1e9;

        self::assertFalse($healthy);
        self::assertLessThan(3.0, $elapsed);
        self::assertCount(1, $logger->records);
        self::assertSame(LogLevel::ERROR, $logger->records[0]['level']);
        self::assertSame('redis', $logger->records[0]['context']['check'] ?? null);
    }

    private static function redisUrl(): string
    {
        // Chargée par tests/bootstrap.php depuis .env, ou fournie par la CI
        $url = $_SERVER['REDIS_URL'] ?? $_ENV['REDIS_URL'] ?? null;
        self::assertIsString($url, 'REDIS_URL must be defined.');

        return $url;
    }
}
