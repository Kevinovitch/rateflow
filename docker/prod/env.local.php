<?php

// Copié en /app/.env.local.php dans l'image de production : Symfony le charge à la place des
// fichiers .env, exclus de l'image. Valeurs non sensibles uniquement ; les variables
// d'environnement réelles l'emportent. DATABASE_URL, REDIS_URL, APP_SECRET et les clés JWT
// (JWT_SECRET_KEY, JWT_PUBLIC_KEY, JWT_PASSPHRASE : contenu des clés PEM, ADR 0018) n'ont
// volontairement aucune valeur par défaut : leur absence à l'exécution est une erreur.
return [
    'APP_ENV' => 'prod',
    'APP_DEBUG' => '0',
    'APP_SHARE_DIR' => 'var/share',
    'DEFAULT_URI' => 'http://localhost',
    'FRANKFURTER_BASE_URI' => 'https://api.frankfurter.dev/v2/',
    // Aucun proxy de confiance par défaut ; la définition de tâche ECS fournit le bloc CIDR du VPC (ADR 0019)
    'TRUSTED_PROXIES' => '',
];
