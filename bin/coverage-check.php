<?php

declare(strict_types=1);

/*
 * Échoue si la couverture de lignes d'un rapport Clover est inférieure au seuil.
 *
 * Usage : php bin/coverage-check.php <rapport-clover.xml> [dossier-source]
 *
 * Le fichier peut être inclus (dans un test, par exemple) sans rien exécuter.
 */

const COVERAGE_THRESHOLD = 95;

/**
 * @return array{covered: int, total: int} lignes exécutables couvertes et totales
 */
function readLineCoverage(string $xml): array
{
    $previous = libxml_use_internal_errors(true);
    $report = simplexml_load_string($xml);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    $metrics = false === $report ? null : ($report->xpath('/coverage/project/metrics')[0] ?? null);
    if (null === $metrics) {
        throw new UnexpectedValueException('Rapport Clover invalide : métriques du projet introuvables.');
    }

    $total = filter_var((string) $metrics['statements'], \FILTER_VALIDATE_INT);
    $covered = filter_var((string) $metrics['coveredstatements'], \FILTER_VALIDATE_INT);
    if (false === $total || false === $covered || $covered < 0 || $covered > $total) {
        throw new UnexpectedValueException('Rapport Clover invalide : nombre de lignes incohérent.');
    }

    return ['covered' => $covered, 'total' => $total];
}

function containsPhpFile(string $directory): bool
{
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file instanceof SplFileInfo && 'php' === $file->getExtension()) {
            return true;
        }
    }

    return false;
}

/**
 * @return array{exitCode: int, message: string}
 */
function checkCoverage(string $reportPath, string $sourceDirectory): array
{
    // Le domaine contient du code depuis RFL-6 : un dossier vide ou sans ligne exécutable
    // signale une erreur de configuration et bloque au lieu d'avertir
    $nothingToCover = [
        'exitCode' => 1,
        'message' => sprintf('ERREUR : aucune ligne exécutable dans %s, la couverture ne peut pas être vérifiée.', $sourceDirectory),
    ];

    if (!is_dir($sourceDirectory)) {
        return ['exitCode' => 1, 'message' => sprintf('ERREUR : dossier source introuvable : %s', $sourceDirectory)];
    }

    if (!containsPhpFile($sourceDirectory)) {
        return $nothingToCover;
    }

    $xml = is_file($reportPath) ? file_get_contents($reportPath) : false;
    if (false === $xml) {
        return ['exitCode' => 1, 'message' => sprintf('ERREUR : rapport Clover introuvable : %s', $reportPath)];
    }

    try {
        ['covered' => $covered, 'total' => $total] = readLineCoverage($xml);
    } catch (UnexpectedValueException $exception) {
        return ['exitCode' => 1, 'message' => 'ERREUR : ' . $exception->getMessage()];
    }

    if (0 === $total) {
        return $nothingToCover;
    }

    // Comparaison en entiers ; l'affichage est tronqué pour ne jamais arrondir vers le seuil
    $passed = $covered * 100 >= COVERAGE_THRESHOLD * $total;

    return [
        'exitCode' => $passed ? 0 : 1,
        'message' => sprintf(
            '%s : %.2f %% de lignes couvertes (%d/%d), minimum requis %d %%.',
            $passed ? 'OK' : 'ÉCHEC',
            intdiv($covered * 10000, $total) / 100,
            $covered,
            $total,
            COVERAGE_THRESHOLD,
        ),
    ];
}

$script = $_SERVER['SCRIPT_FILENAME'] ?? null;
if (is_string($script) && __FILE__ === realpath($script)) {
    $arguments = $_SERVER['argv'] ?? [];
    $reportPath = is_array($arguments) ? ($arguments[1] ?? null) : null;
    $sourceDirectory = is_array($arguments) ? ($arguments[2] ?? 'src/Domain') : 'src/Domain';

    if (!is_string($reportPath) || !is_string($sourceDirectory)) {
        fwrite(\STDERR, "Usage : php bin/coverage-check.php <rapport-clover.xml> [dossier-source]\n");
        exit(2);
    }

    ['exitCode' => $exitCode, 'message' => $message] = checkCoverage($reportPath, $sourceDirectory);
    fwrite(0 === $exitCode ? \STDOUT : \STDERR, $message . "\n");
    exit($exitCode);
}
