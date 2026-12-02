<?php

declare(strict_types=1);

namespace App\Infrastructure\Logging;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Donne au service exception_listener de Symfony la classe HttpErrorListener : mêmes arguments, plus la
 * table exception_to_status d'API Platform (RFL-24, docs/adr/0019-journaux-json-et-correlation.md).
 * Enregistrée par App\Kernel::build().
 */
final class LogLevelPass implements CompilerPassInterface
{
    private const string SERVICE = 'exception_listener';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(self::SERVICE)) {
            return;
        }

        $container->getDefinition(self::SERVICE)
            ->setClass(HttpErrorListener::class)
            ->setArgument('$exceptionToStatus', '%api_platform.exception_to_status%');
    }
}
