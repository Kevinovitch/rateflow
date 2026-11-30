# 0005. Image Docker de production

## Statut

Accepté (RFL-5, appliqué à RFL-21).

## Contexte

RateFlow sera déployé sur AWS ECS Fargate. Il faut une image de production distincte de l'environnement de dev (`docker/php`, Debian, avec Composer, pcov et le code monté en volume) : petite, sans outil de développement, immuable, et sans aucun secret, puisqu'elle sera stockée dans un registre et peut être tirée par toute personne qui y a accès.

## Décision

- **Un Dockerfile multi-stage, `docker/prod/Dockerfile`** (contexte : la racine du dépôt) : un stage `vendor` (`composer:2`, dépendances sans dev, autoloader `--classmap-authoritative`), un stage `app` (PHP-FPM) et un stage `web` (nginx). Composer, pcov et xdebug n'entrent pas dans l'image finale ; seules les extensions intl, pdo_pgsql, opcache et redis sont compilées, et les paquets de compilation sont retirés dans la même couche.
- **Alpine en production, Debian en dev** : l'image `app` fait environ 170 Mo non compressés (seuil vérifié en CI : 200 Mo), et Alpine embarque moins de paquets, donc moins de surface d'attaque et moins de CVE à suivre. Les données ICU se limitent à la locale `en` (`icu-data-en`) : `icu-data-full` pèse 31 Mo et aucun code ne fait encore de formatage localisé.
- **Deux images, `app` et `web`, dans une même tâche Fargate** : PHP-FPM écoute sur 9000, nginx sur 8080 et transmet à `127.0.0.1:9000` (les conteneurs d'une tâche partagent leur interface réseau) ; l'adresse se change par `PHP_FPM_UPSTREAM`. Chaque image a un rôle, une taille et des journaux propres. Le stage `web` part de `nginxinc/nginx-unprivileged`, variante officielle déjà prévue pour tourner sans root (UID 101) ; l'image `app` tourne sous l'UID 1000.
- **Image immuable** : cache Symfony préchauffé et assets installés au build ; `opcache.validate_timestamps=0` et préchargement (`opcache.preload=config/preload.php`) ; le code appartient à root, l'utilisateur d'exécution ne peut écrire que dans `var/`. Tout changement de code passe par une nouvelle image.
- **Configuration et secrets à l'exécution** : aucun fichier `.env` n'entre dans l'image (`.dockerignore`). `docker/prod/env.local.php`, copié en `.env.local.php`, ne fixe que des valeurs non sensibles (`APP_ENV=prod`, `APP_DEBUG=0`, ...). `DATABASE_URL`, `REDIS_URL` et `APP_SECRET` n'ont aucune valeur par défaut : ils seront injectés par la définition de tâche ECS (depuis Secrets Manager ou SSM), et leur absence fait échouer `/health`, donc le déploiement (ADR 0004).
- **Journaux sur stdout/stderr** (PHP-FPM, Symfony, nginx), collectés par le pilote de journaux de la tâche.

## Alternatives

- **Debian (`php:8.3-fpm`) en production, comme en dev** : parité totale avec le dev, mais une image nettement plus lourde (base `php:8.3-fpm` : environ 520 Mo non compressés, contre 96 Mo pour `php:8.3-fpm-alpine`) et davantage de paquets à surveiller.
- **FrankenPHP (une seule image, serveur web intégré)** : supprime le couple nginx/PHP-FPM, mais change la stack d'exécution (serveur Caddy, mode worker éventuel) par rapport au dev et à ce que l'équipe connaît ; à réévaluer dans un ADR dédié si les performances l'exigent.
- **Une seule image avec nginx et PHP-FPM sous un superviseur** : deux processus par conteneur, un superviseur à maintenir, et une santé du conteneur qui ne reflète plus un seul processus.
- **`composer dump-env prod` au build** : figerait dans l'image les valeurs de `.env`, dont des identifiants de dev et `APP_SECRET`.

## Conséquences

- **Contrepartie de musl** (libc d'Alpine) : comportements parfois différents de la glibc du dev (résolution DNS, locales, performances de certaines fonctions). Les tests tournent sur Debian ; le smoke test de la CI (`/health` sur l'image construite, avec PostgreSQL et Redis) est le filet minimal contre ces écarts.
- Un formatage localisé autre que `en` (montants en `fr_FR`, par exemple) exigera d'ajouter `icu-data-full` à l'image ; sinon ICU retombe silencieusement sur `en`.
- Pas de modification à chaud : un correctif, même d'une ligne, demande une nouvelle image et un déploiement.
- Le cache applicatif (`var/cache/prod/pools`) est local à chaque tâche et perdu à chaque déploiement, ce qui est acceptable tant qu'il ne sert qu'aux métadonnées du framework.
- Pas de `opcache.preload_user` : l'image tourne toujours sous l'utilisateur `app`, où ce réglage est ignoré. Lancée sous root, PHP-FPM refuserait de démarrer à cause du préchargement : c'est voulu.
