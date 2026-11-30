<?php

declare(strict_types=1);

namespace App\Infrastructure\Health;

use App\Application\Health\HealthCheck;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Ouvre une connexion à chaque vérification et envoie PING. Les timeouts courts
 * l'emportent sur les valeurs par défaut (30 s à la connexion, lecture illimitée),
 * mais un paramètre timeout ou read_timeout présent dans le DSN reste prioritaire.
 */
final readonly class RedisHealthCheck implements HealthCheck
{
    private const float TIMEOUT_SECONDS = 2.0;

    public function __construct(
        #[Autowire(env: 'REDIS_URL')]
        private string $dsn,
        private LoggerInterface $logger,
    ) {}

    public function name(): string
    {
        return 'redis';
    }

    public function check(): bool
    {
        try {
            $connection = RedisAdapter::createConnection($this->dsn, [
                'timeout' => self::TIMEOUT_SECONDS,
                'read_timeout' => self::TIMEOUT_SECONDS,
                'retry_interval' => 0,
                'lazy' => false,
            ]);

            // Seul client installé (ext-redis) ; un DSN de cluster ou de sentinelle n'est pas prévu
            if (!$connection instanceof \Redis) {
                throw new \LogicException(\sprintf('Expected a phpredis connection, got "%s".', get_debug_type($connection)));
            }

            // Un échec réseau lève une exception ; false couvre une réponse négative
            if (false === $connection->ping()) {
                throw new \UnexpectedValueException('PING was not acknowledged.');
            }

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
