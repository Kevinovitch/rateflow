<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Front sans Node (RFL-25) : AssetMapper et importmap remplacent npm et tout bundler.
 */
final class NoNodeToolchainTest extends TestCase
{
    private const array NODE_FILES = ['package.json', 'package-lock.json', 'yarn.lock', 'pnpm-lock.yaml', 'node_modules'];

    /** Dossiers générés ou de dépendances PHP, hors du code du projet */
    private const array SKIPPED_DIRECTORIES = ['.git', 'vendor', 'var'];

    public function testRepositoryHasNoNodeToolchain(): void
    {
        $root = \dirname(__DIR__, 2);
        $directories = new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            static fn(\SplFileInfo $file): bool => !($file->isDir() && \in_array($file->getFilename(), self::SKIPPED_DIRECTORIES, true)),
        );

        $found = [];
        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator($directories, \RecursiveIteratorIterator::SELF_FIRST) as $file) {
            if (\in_array($file->getFilename(), self::NODE_FILES, true)) {
                $found[] = substr($file->getPathname(), \strlen($root) + 1);
            }
        }

        self::assertSame([], $found);
    }
}
