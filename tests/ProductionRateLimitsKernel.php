<?php

declare(strict_types=1);

namespace App\Tests;

use App\Kernel;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Yaml\Yaml;

/**
 * Kernel de l'environnement test, avec les limites de débit de production (RFL-19).
 *
 * L'environnement test relève les limites (when@test de config/packages/rate_limiter.yaml) pour que
 * les autres tests n'en dépendent pas. Ce kernel rétablit les valeurs déclarées hors when@test, lues
 * dans le fichier : les tests de la limitation vérifient donc la configuration de production.
 *
 * Cache à part (var/cache/test_production_rate_limits) : son conteneur diffère de celui du kernel
 * de test. Son nom de classe change aussi l'espace de noms des pools de cache, donc des compteurs.
 */
final class ProductionRateLimitsKernel extends Kernel
{
    private const string CONFIG = '/config/packages/rate_limiter.yaml';

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        parent::registerContainerConfiguration($loader);

        // Chargé après la configuration de l'application : ces paramètres l'emportent sur when@test
        $loader->load(function (ContainerBuilder $container): void {
            foreach (self::productionParameters($this->getProjectDir()) as $name => $value) {
                $container->setParameter($name, $value);
            }
        });
    }

    public function getCacheDir(): string
    {
        return $this->getProjectDir() . '/var/cache/' . $this->environment . '_production_rate_limits';
    }

    /**
     * @return array<string, int|string> paramètres app.rate_limit.* hors when@test
     */
    public static function productionParameters(string $projectDir): array
    {
        $config = Yaml::parseFile($projectDir . self::CONFIG);
        if (!\is_array($config) || !\is_array($config['parameters'] ?? null)) {
            throw new \LogicException(\sprintf('No parameters in %s.', self::CONFIG));
        }

        $parameters = [];
        foreach ($config['parameters'] as $name => $value) {
            if (!\is_string($name) || !str_starts_with($name, 'app.rate_limit.')) {
                continue;
            }
            if (!\is_int($value) && !\is_string($value)) {
                throw new \LogicException(\sprintf('Parameter "%s" of %s must be an integer or a string.', $name, self::CONFIG));
            }
            $parameters[$name] = $value;
        }

        return $parameters;
    }
}
