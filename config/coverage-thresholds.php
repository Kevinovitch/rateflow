<?php

declare(strict_types=1);

/*
 * Couverture de lignes minimale par couche (src/<Couche>), en pourcentage, mesurée sur les suites
 * unit, integration et functional réunies ("make coverage", bin/coverage-check.php).
 *
 * Domain : 95 % imposés. Autres couches : mesure initiale (RFL-46) arrondie quelques points en dessous
 * (Application 100 %, Infrastructure 95,2 %, UI 97,1 %).
 */

return [
    'Domain' => 95.0,
    'Application' => 95.0,
    'Infrastructure' => 90.0,
    'UI' => 95.0,
];
