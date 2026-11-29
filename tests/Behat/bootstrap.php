<?php

declare(strict_types=1);

// Fixé avant le chargement des fichiers .env, sinon APP_ENV=dev l'emporterait
$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'test';

require dirname(__DIR__) . '/bootstrap.php';
