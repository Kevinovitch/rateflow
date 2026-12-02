# 0019. Journaux JSON vers CloudWatch, identifiant de corrélation et proxies de confiance

## Statut

Accepté (RFL-24). Remplace partiellement [0017](0017-limitation-de-debit.md) (IP du client derrière l'équilibreur).

## Contexte

En production, l'application tourne sur ECS Fargate derrière un ALB ([ADR 0006](0006-infrastructure-terraform.md)). Le pilote `awslogs` de la définition de tâche envoie déjà stdout et stderr de chaque conteneur à un groupe CloudWatch (`/ecs/rateflow/app`, `/ecs/rateflow/web`, rétention 7 jours). Jusqu'ici, sans Monolog, le logger par défaut de Symfony y écrivait du texte libre, sans lien entre les lignes d'une même requête : impossible de retrouver ce qu'a vécu la requête dont un client signale l'échec. Toute 4xx (erreur du client) était journalisée en `error`, et une exception du Domain traduite en 422 en `critical`, ce qui noie les vraies erreurs. Enfin, sans proxies de confiance, `Request::getClientIp()` vaut l'adresse de l'ALB pour toutes les requêtes (conséquence relevée par l'ADR 0017).

## Décision

- **Monolog** (`symfony/monolog-bundle`). En `prod` : un seul handler `stream` sur `php://stderr`, **une ligne JSON par entrée** (`monolog.formatter.json`), niveau `info`, **sans tampon** `fingers_crossed` (une requête réussie doit pouvoir être retrouvée : elle laisse au moins la ligne « Matched route » du routeur). Sans les canaux `deprecation` (bruit) et `doctrine` (connexion à chaque requête ; une erreur SQL remonte en exception, journalisée par le canal `request`). L'image PHP-FPM officielle transmet la sortie des workers telle quelle (`catch_workers_output = yes`, `decorate_workers_output = no`), donc le JSON arrive intact dans CloudWatch. Dev : fichier `var/log/dev.log` inchangé.
- **Identifiant de corrélation, dans l'Infrastructure** (`App\Infrastructure\Logging`), jamais dans le Domain ni l'Application, qui ignorent HTTP :
  - `RequestIdListener` (`kernel.request`, priorité 4096, avant tout autre écouteur) reprend l'en-tête `X-Request-Id` reçu **s'il est valide** : `^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$`, donc 128 caractères au plus, sans espace, guillemet ni caractère de contrôle (il est recopié dans les journaux et dans la réponse : pas d'injection de ligne ni d'en-tête). Sinon, un **UUID v4** est généré. Reprendre l'identifiant d'un appelant permet de suivre une requête d'un service à l'autre.
  - `RequestIdProcessor` (`#[AsMonologProcessor]`, tous canaux et handlers) ajoute `extra.request_id` à **chaque** ligne écrite pendant la requête. Hors requête (commandes), rien n'est ajouté.
  - Le même écouteur pose l'en-tête `X-Request-Id` sur **toute** réponse principale (`kernel.response`, priorité -4096) : réussite, Problem Details, refus du firewall, 500.
  - `RequestId` implémente `ResetInterface` : remis à zéro entre deux requêtes d'un même processus.
- **Niveaux** : `HttpErrorListener` remplace la classe du service `exception_listener` de Symfony (passe de compilation `LogLevelPass`, enregistrée par `App\Kernel`). Une exception dont le statut est **4xx** (exception HTTP, ou exception du Domain traduite par la table `exception_to_status` d'API Platform, première classe correspondante comme `ProblemDetailsExceptionListener`) est journalisée en **`info`**. Les 5xx et les exceptions sans statut gardent le niveau de Symfony (`critical`).
- **Proxies de confiance** : `framework.trusted_proxies: '%env(TRUSTED_PROXIES)%'` et `trusted_headers: [x-forwarded-for, x-forwarded-proto, x-forwarded-port]`. `TRUSTED_PROXIES` est vide par défaut (`.env`, `docker/prod/env.local.php`) : aucun en-tête `X-Forwarded-*` n'est cru en local. En production, la définition de tâche le renseigne avec le **bloc CIDR du VPC** (`var.vpc_cidr`) : les adresses de l'ALB changent, mais restent dans ce bloc. nginx transmet à PHP-FPM l'adresse de l'ALB (`REMOTE_ADDR`) et les en-têtes reçus. Pas de `x-forwarded-host` : l'ALB ne l'envoie pas.
- **Tests** : handler `captured` (Monolog `TestHandler`) en environnement `test`, avec le formateur JSON de la production ; `.env.test` fait confiance à `192.0.2.0/24` (TEST-NET-1), hors de l'adresse du client de test. Test Terraform hors ligne (`infra/prod/tests/logs.tftest.hcl`) : pilote `awslogs`, rétention bornée, `TRUSTED_PROXIES` = bloc du VPC.

## Effets des proxies de confiance

- **Sur les journaux** : toute adresse journalisée à partir de `Request::getClientIp()` (canal `security`, par exemple) est celle du client, non plus celle de l'ALB. Symfony lit `X-Forwarded-For` de droite à gauche et s'arrête à la première adresse non fiable : un client qui y glisse une fausse adresse ne la voit pas retenue, puisque l'ALB ajoute à droite celle qu'il a vue. L'identifiant `X-Request-Id`, lui, ne dépend pas des proxies.
- **Sur le `login_throttling` de RFL-19** ([ADR 0017](0017-limitation-de-debit.md)) : la clé « adresse + IP » et la limite de 25 échecs par minute « par IP » portent désormais sur l'IP réelle du client. Sans ce réglage, tous les clients partageaient l'IP de l'ALB : 25 échecs par minute, toutes adresses confondues, bloquaient la connexion de tout le monde, et un attaquant pouvait le provoquer à dessein. La limite des conversions, par utilisateur, n'est pas concernée.

## Alternatives

- **Handler CloudWatch dans l'application** (SDK AWS, `PutLogEvents`) : dépendance et permissions IAM de plus, appels réseau synchrones pendant la requête ; le pilote `awslogs` fait déjà ce travail hors du processus PHP.
- **`fingers_crossed` (recette Symfony)** : n'écrit rien pour une requête sans erreur ; le DoD exige de retrouver n'importe quelle requête.
- **`X-Amzn-Trace-Id` de l'ALB comme identifiant** : n'existe pas en local ni derrière un autre proxy, et son format est propre à AWS. Il reste accepté s'il est envoyé en `X-Request-Id` (il respecte le format).
- **Niveaux par classe (`framework.exceptions`)** : une ligne par classe d'exception, à tenir à jour (et les exceptions du Domain en double avec `exception_to_status`) ; le statut est le critère voulu.
- **`TRUSTED_PROXIES=REMOTE_ADDR` ou `0.0.0.0/0`** : fait confiance à n'importe quel émetteur, qui choisirait alors son IP (et contournerait le `login_throttling`). Le bloc du VPC suffit : seul l'ALB atteint les tâches (groupe de sécurité).

## Conséquences

- Une requête se retrouve dans CloudWatch Logs Insights par `filter extra.request_id = "…"` (README, « Journaux et corrélation »).
- Volume : au moins une ligne `info` par requête ; rétention 7 jours (coût négligeable pour la démo).
- PHP-FPM découpe une ligne au-delà de `log_limit` (8192 octets dans l'image officielle) : une exception très imbriquée peut produire une ligne JSON tronquée, illisible par Logs Insights (elle reste visible en texte).
- Le journal d'accès de PHP-FPM, en texte, partage le groupe `/ecs/rateflow/app` ; les requêtes Logs Insights sur les champs JSON l'ignorent.
- Toute machine du VPC peut fixer `X-Forwarded-For` : acceptable tant que seul l'ALB y atteint les tâches. Un autre proxy devant l'application (CloudFront…) exigera d'élargir `TRUSTED_PROXIES`.
