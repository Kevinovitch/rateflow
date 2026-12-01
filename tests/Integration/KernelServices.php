<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Accès au conteneur de test pour les tests qui ne peuvent pas étendre KernelTestCase,
 * comme les tests de contrat d'un port (tests/Contract) qui étendent TestCase.
 *
 * Jamais exécutée comme test : abstraite, et hors du suffixe *Test.php.
 */
abstract class KernelServices extends KernelTestCase
{
    /**
     * Service du conteneur de test (services privés compris) ; démarre le kernel au besoin.
     *
     * @template T of object
     *
     * @param class-string<T> $id service dont l'identifiant est le nom de la classe ou de l'interface
     *
     * @return T
     */
    public static function get(string $id): object
    {
        $service = static::getContainer()->get($id);

        if (!$service instanceof $id) {
            throw new \LogicException(sprintf('Service "%s" is not an instance of itself.', $id));
        }

        return $service;
    }

    /**
     * Pool de cache du conteneur de test, par identifiant de service (par exemple cache.exchange_rates).
     */
    public static function cachePool(string $id): CacheItemPoolInterface
    {
        $pool = static::getContainer()->get($id);

        if (!$pool instanceof CacheItemPoolInterface) {
            throw new \LogicException(sprintf('Service "%s" is not a cache pool.', $id));
        }

        return $pool;
    }

    /**
     * Paramètre du conteneur de test ; démarre le kernel au besoin.
     */
    public static function parameter(string $name): mixed
    {
        return static::getContainer()->getParameter($name);
    }

    public static function shutdown(): void
    {
        static::ensureKernelShutdown();
    }
}
