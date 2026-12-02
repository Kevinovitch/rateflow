<?php

declare(strict_types=1);

/*
 * Échoue si la couverture de lignes d'une couche (src/<Couche>) est inférieure à son seuil.
 *
 * Usage : php bin/coverage-check.php <rapport-clover.xml> [fichier-de-seuils]
 * Seuils par défaut : config/coverage-thresholds.php (tableau couche => pourcentage minimal).
 *
 * Le fichier peut être inclus (dans un test, par exemple) sans rien exécuter.
 */

const DEFAULT_THRESHOLDS_FILE = __DIR__ . '/../config/coverage-thresholds.php';

/**
 * Lignes exécutables couvertes et totales de chaque couche, d'après le chemin des fichiers
 * (…/src/<Couche>/…). Les fichiers hors couche (src/Kernel.php) sont ignorés.
 *
 * @return array<string, array{covered: int, total: int}>
 */
function readLayerCoverage(string $xml): array
{
    $previous = libxml_use_internal_errors(true);
    $report = simplexml_load_string($xml);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    $files = false === $report ? false : $report->xpath('/coverage/project//file');
    if (false === $files || null === $files) {
        throw new UnexpectedValueException('Rapport Clover invalide : fichiers du projet introuvables.');
    }

    $layers = [];
    foreach ($files as $file) {
        if (1 !== preg_match('#/src/([^/]+)/#', (string) $file['name'], $matches)) {
            continue;
        }

        $metrics = $file->metrics;
        $total = filter_var((string) $metrics['statements'], \FILTER_VALIDATE_INT);
        $covered = filter_var((string) $metrics['coveredstatements'], \FILTER_VALIDATE_INT);
        if (false === $total || false === $covered || $covered < 0 || $covered > $total) {
            throw new UnexpectedValueException(sprintf('Rapport Clover invalide : nombre de lignes incohérent pour %s.', (string) $file['name']));
        }

        $layer = $matches[1];
        $layers[$layer] ??= ['covered' => 0, 'total' => 0];
        $layers[$layer]['covered'] += $covered;
        $layers[$layer]['total'] += $total;
    }

    return $layers;
}

/**
 * @return array<string, float>
 */
function readThresholds(string $path): array
{
    $thresholds = is_file($path) ? require $path : null;
    if (!is_array($thresholds) || [] === $thresholds) {
        throw new UnexpectedValueException(sprintf('Seuils introuvables ou vides : %s', $path));
    }

    $valid = [];
    foreach ($thresholds as $layer => $threshold) {
        if (!is_string($layer) || !is_int($threshold) && !is_float($threshold) || $threshold < 0 || $threshold > 100) {
            throw new UnexpectedValueException(sprintf('Seuil invalide dans %s : chaque couche attend un pourcentage entre 0 et 100.', $path));
        }
        $valid[$layer] = (float) $threshold;
    }

    return $valid;
}

/** Pourcentage en dixièmes, sous la forme « 81,2 % ». */
function formatTenths(int $tenths): string
{
    return sprintf('%d,%d %%', intdiv($tenths, 10), $tenths % 10);
}

/**
 * @return array{exitCode: int, message: string, failures: list<string>}
 */
function checkCoverage(string $reportPath, string $thresholdsPath = DEFAULT_THRESHOLDS_FILE): array
{
    $xml = is_file($reportPath) ? file_get_contents($reportPath) : false;
    if (false === $xml) {
        return coverageError(sprintf('rapport Clover introuvable : %s', $reportPath));
    }

    try {
        $thresholds = readThresholds($thresholdsPath);
        $layers = readLayerCoverage($xml);
    } catch (UnexpectedValueException $exception) {
        return coverageError($exception->getMessage());
    }

    $lines = [];
    $failures = [];
    foreach ($thresholds as $layer => $threshold) {
        ['covered' => $covered, 'total' => $total] = $layers[$layer] ?? ['covered' => 0, 'total' => 0];

        // Une couche sans ligne exécutable signale une erreur de configuration (source PHPUnit, nom de couche)
        if (0 === $total) {
            $failures[] = sprintf('%s : aucune ligne exécutable dans le rapport, la couverture ne peut pas être vérifiée.', $layer);
            continue;
        }

        // Comparaison en entiers (dixièmes de point) ; la mesure est tronquée pour ne jamais arrondir vers le seuil
        $measured = intdiv($covered * 1000, $total);
        $required = (int) round($threshold * 10);
        $line = sprintf('%s : %s (%d/%d), minimum %s', $layer, formatTenths($measured), $covered, $total, formatTenths($required));

        if ($measured >= $required) {
            $lines[] = 'OK     ' . $line;
        } else {
            $lines[] = 'ÉCHEC  ' . $line;
            $failures[] = sprintf('%s : %s < %s (écart %s points)', $layer, formatTenths($measured), formatTenths($required), rtrim(formatTenths($required - $measured), ' %'));
        }
    }

    if ([] === $failures) {
        return ['exitCode' => 0, 'message' => implode("\n", [...$lines, 'Couverture conforme aux seuils de toutes les couches.']), 'failures' => []];
    }

    return ['exitCode' => 1, 'message' => implode("\n", [...$lines, '', 'Seuil(s) non atteint(s) :', ...$failures]), 'failures' => $failures];
}

/**
 * @return array{exitCode: int, message: string, failures: list<string>}
 */
function coverageError(string $reason): array
{
    return ['exitCode' => 1, 'message' => 'ERREUR : ' . $reason, 'failures' => [$reason]];
}

$script = $_SERVER['SCRIPT_FILENAME'] ?? null;
if (is_string($script) && __FILE__ === realpath($script)) {
    $arguments = $_SERVER['argv'] ?? [];
    $reportPath = is_array($arguments) ? ($arguments[1] ?? null) : null;
    $thresholdsPath = is_array($arguments) ? ($arguments[2] ?? DEFAULT_THRESHOLDS_FILE) : DEFAULT_THRESHOLDS_FILE;

    if (!is_string($reportPath) || !is_string($thresholdsPath)) {
        fwrite(\STDERR, "Usage : php bin/coverage-check.php <rapport-clover.xml> [fichier-de-seuils]\n");
        exit(2);
    }

    ['exitCode' => $exitCode, 'message' => $message, 'failures' => $failures] = checkCoverage($reportPath, $thresholdsPath);
    fwrite(0 === $exitCode ? \STDOUT : \STDERR, $message . "\n");

    // Annotations visibles dans le résumé du job GitHub Actions
    if ('true' === getenv('GITHUB_ACTIONS')) {
        foreach ($failures as $failure) {
            echo '::error title=Couverture::' . $failure . "\n";
        }
    }

    exit($exitCode);
}
