<?php

// Copié en /app/.env.local.php dans l'image de production : Symfony le charge à la place des
// fichiers .env, exclus de l'image. Valeurs non sensibles uniquement ; les variables
// d'environnement réelles l'emportent. DATABASE_URL, REDIS_URL et APP_SECRET n'ont
// volontairement aucune valeur par défaut : leur absence à l'exécution est une erreur.
return [
    'APP_ENV' => 'prod',
    'APP_DEBUG' => '0',
    'APP_SHARE_DIR' => 'var/share',
    'DEFAULT_URI' => 'http://localhost',
    'FRANKFURTER_BASE_URI' => 'https://api.frankfurter.dev/v2/',
];
