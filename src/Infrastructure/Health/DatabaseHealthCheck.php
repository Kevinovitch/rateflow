<?php

declare(strict_types=1);

namespace App\Infrastructure\Health;

use App\Application\Health\HealthCheck;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

/**
 * Exécute « SELECT 1 » sur la connexion de l'application. Le timeout de connexion
 * est celui de la connexion DBAL (config/packages/doctrine.yaml).
 */
final readonly class DatabaseHealthCheck implements HealthCheck
{
    public function __construct(
        private Connection $connection,
        private LoggerInterface $logger,
    ) {}

    public function name(): string
    {
        return 'database';
    }

    public function check(): bool
    {
        try {
            $this->connection->executeQuery('SELECT 1')->fetchOne();

            return true;
        } catch (\Throwable $exception) {
            $this->logger->error('Health check "{check}" failed: {message}', [
                'check' => $this->name(),
                'message' => $exception->getMessage(),
                'exception' => $exception,
            ]);

            return false;
        }
    }
}
