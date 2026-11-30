<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Health;

use App\Infrastructure\Health\DatabaseHealthCheck;
use App\Tests\Double\SpyLogger;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Psr\Log\LogLevel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DatabaseHealthCheckTest extends KernelTestCase
{
    /** Adresse non routable (RFC 5737) : la connexion n'aboutit ni n'est refusée, seul le timeout l'arrête. */
    private const string UNREACHABLE_HOST = '192.0.2.1';

    public function testReachableDatabaseIsHealthy(): void
    {
        $logger = new SpyLogger();

        self::assertTrue((new DatabaseHealthCheck(self::connection(), $logger))->check());
        self::assertSame([], $logger->records);
    }

    public function testUnreachableDatabaseFailsQuicklyAndLogsTheCause(): void
    {
        // Mêmes paramètres que la connexion configurée (dont le timeout), hôte injoignable
        $params = self::connection()->getParams();
        $params['host'] = self::UNREACHABLE_HOST;
        $logger = new SpyLogger();
        $check = new DatabaseHealthCheck(DriverManager::getConnection($params), $logger);

        $start = hrtime(true);
        $healthy = $check->check();
        $elapsed = (hrtime(true) - $start) / 1e9;

        self::assertFalse($healthy);
        self::assertLessThan(3.0, $elapsed);
        self::assertCount(1, $logger->records);
        self::assertSame(LogLevel::ERROR, $logger->records[0]['level']);
        self::assertSame('database', $logger->records[0]['context']['check'] ?? null);
    }

    private static function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
