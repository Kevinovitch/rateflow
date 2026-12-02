<?php

declare(strict_types=1);

namespace App\Tests\Unit\Architecture;

use App\Application\Bus\QueryHandler;
use PHPUnit\Framework\TestCase;

/**
 * Toutes les queries passent par le QueryBus (docs/adr/0012-messenger-bus-de-queries.md, RFL-47) :
 * aucune classe de src/UI ne dépend d'un handler de query, ni par son constructeur, ni par une
 * propriété, ni par un import « use ».
 *
 * Garde-fou complémentaire de deptrac.yaml, qui raisonne par couche et ne distingue pas un handler
 * d'une autre classe de l'Application.
 */
final class UiDoesNotDependOnQueryHandlersTest extends TestCase
{
    private const string UI_DIRECTORY = __DIR__ . '/../../../src/UI';
    private const string UI_NAMESPACE = 'App\\UI\\';

    public function testUiClassesDoNotDependOnQueryHandlers(): void
    {
        $violations = [];
        foreach (self::uiFiles() as $relativePath => $file) {
            foreach (self::dependencies($relativePath, $file) as $origin => $dependency) {
                if (self::isQueryHandler($dependency)) {
                    $violations[] = \sprintf('%s : %s dépend de %s', $relativePath, $origin, $dependency);
                }
            }
        }

        self::assertSame([], $violations, 'Envoyer la query sur le QueryBus au lieu d\'appeler son handler.');
    }

    public function testUiDirectoryIsScanned(): void
    {
        self::assertNotEmpty(iterator_to_array(self::uiFiles()), 'Aucun fichier PHP trouvé dans src/UI.');
    }

    /**
     * @return \Generator<string, string> chemin relatif à src/UI => chemin absolu
     */
    private static function uiFiles(): \Generator
    {
        $root = realpath(self::UI_DIRECTORY);
        self::assertIsString($root, 'Répertoire src/UI introuvable.');

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && 'php' === $file->getExtension()) {
                yield substr($file->getPathname(), \strlen($root) + 1) => $file->getPathname();
            }
        }
    }

    /**
     * Classes référencées par les imports du fichier et par le constructeur et les propriétés de sa classe.
     *
     * @return \Generator<string, string> origine de la dépendance => nom de classe
     */
    private static function dependencies(string $relativePath, string $file): \Generator
    {
        $source = file_get_contents($file);
        self::assertIsString($source);

        foreach (self::imports($source) as $import) {
            yield 'use ' . $import => $import;
        }

        $class = self::UI_NAMESPACE . str_replace(['/', '.php'], ['\\', ''], $relativePath);
        if (!class_exists($class) && !interface_exists($class) && !trait_exists($class) && !enum_exists($class)) {
            return;
        }

        $reflection = new \ReflectionClass($class);
        foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
            foreach (self::classNames($parameter->getType()) as $name) {
                yield 'constructeur ($' . $parameter->getName() . ')' => $name;
            }
        }
        foreach ($reflection->getProperties() as $property) {
            foreach (self::classNames($property->getType()) as $name) {
                yield 'propriété $' . $property->getName() => $name;
            }
        }
    }

    /**
     * Imports de classes en tête de fichier (« use A\B; », « use A\B as C; », « use A\{B, C}; »).
     *
     * @return list<string>
     */
    private static function imports(string $source): array
    {
        $tokens = \PhpToken::tokenize($source);
        $imports = [];
        $depth = 0;
        $count = \count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];
            if ($token->is(['{', \T_CURLY_OPEN, \T_DOLLAR_OPEN_CURLY_BRACES])) {
                ++$depth;
            } elseif ($token->is('}')) {
                --$depth;
            } elseif (0 === $depth && $token->is(\T_USE)) {
                $statement = '';
                for (++$i; $i < $count && !$tokens[$i]->is(';'); ++$i) {
                    $statement .= $tokens[$i]->text;
                }
                array_push($imports, ...self::importedNames($statement));
            }
        }

        return $imports;
    }

    /**
     * @return list<string>
     */
    private static function importedNames(string $statement): array
    {
        $statement = trim($statement);
        if (str_starts_with($statement, 'function ') || str_starts_with($statement, 'const ')) {
            return [];
        }

        $names = [];
        if (1 === preg_match('/^(?<prefix>[^{]+)\{(?<members>[^}]*)\}$/', $statement, $group)) {
            foreach (explode(',', $group['members']) as $member) {
                if ('' !== trim($member)) {
                    $names[] = trim($group['prefix']) . self::withoutAlias($member);
                }
            }
        } else {
            foreach (explode(',', $statement) as $member) {
                $names[] = self::withoutAlias($member);
            }
        }

        return array_map(static fn(string $name): string => ltrim($name, '\\'), $names);
    }

    private static function withoutAlias(string $member): string
    {
        return trim((string) preg_replace('/\s+as\s+\w+$/i', '', trim($member)));
    }

    /**
     * @return list<string>
     */
    private static function classNames(?\ReflectionType $type): array
    {
        if ($type instanceof \ReflectionNamedType) {
            return $type->isBuiltin() ? [] : [$type->getName()];
        }
        if ($type instanceof \ReflectionUnionType || $type instanceof \ReflectionIntersectionType) {
            return array_merge(...array_map(self::classNames(...), $type->getTypes()));
        }

        return [];
    }

    private static function isQueryHandler(string $name): bool
    {
        return (class_exists($name) || interface_exists($name))
            && is_subclass_of($name, QueryHandler::class);
    }
}
