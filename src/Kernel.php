<?php

declare(strict_types=1);

namespace App;

use App\Infrastructure\Logging\LogLevelPass;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    protected function build(ContainerBuilder $container): void
    {
        // Niveau de journalisation des exceptions 4xx (RFL-24, docs/adr/0019-journaux-json-et-correlation.md)
        $container->addCompilerPass(new LogLevelPass());
    }
}
