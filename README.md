# rateflow

[![CI](https://github.com/Kevinovitch/rateflow/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/Kevinovitch/rateflow/actions/workflows/ci.yml?query=branch%3Amain)

Currency converter web app &amp; REST API in PHP, with authentication, deployed on AWS

## Démarrage

Prérequis : Docker avec Compose v2.

```bash
make build
make up
make install
make jwt-keys
```

`make jwt-keys` génère la paire de clés RS256 qui signe les access tokens JWT, dans `config/jwt/` (ignoré par git : les clés ne sont jamais commitées). Il ne fait rien si elles existent déjà ; les cibles de tests l'appellent d'elles-mêmes. Les chemins des clés et leur passphrase viennent des variables `JWT_SECRET_KEY`, `JWT_PUBLIC_KEY` et `JWT_PASSPHRASE` (valeurs de développement dans `.env`).

L'API est ensuite disponible sur http://localhost:8080/api/v1 :

- documentation Swagger UI : http://localhost:8080/api/v1/docs ;
- spécification OpenAPI (JSON) : http://localhost:8080/api/v1/docs.jsonopenapi.

Après le premier démarrage, et à chaque nouvelle migration, créer ou mettre à jour le schéma de la base :

```bash
docker compose exec php bin/console doctrine:migrations:migrate
```

## Front

L'application web (Twig, [src/UI/Web](src/UI/Web)) est servie sur http://localhost:8080/. Elle n'utilise ni Node ni npm : aucun `package.json`, aucun `node_modules`. [AssetMapper](https://symfony.com/doc/current/frontend/asset_mapper.html) sert les fichiers de [assets/](assets/) tels quels, et l'[importmap](importmap.php) déclare les paquets tiers : Pico.css et Stimulus. Leurs fichiers sont téléchargés dans `assets/vendor/` (ignoré par git) par `composer install`, puis servis par l'application : aucun CDN à l'exécution.

```bash
# Ajouter un paquet JS ou CSS (exemple : Pico.css)
docker compose exec php bin/console importmap:require @picocss/pico/css/pico.min.css
# Retélécharger les paquets de importmap.php (fait aussi par composer install)
docker compose exec php bin/console importmap:install
```

En développement, les assets sont servis à la volée. L'image de production les compile au build (`importmap:install` puis `asset-map:compile`, dans `public/assets/` avec des noms versionnés), et nginx les sert directement.

Pages :

| Route | Rôle | Ticket |
|---|---|---|
| `/` | Accueil | RFL-25 |
| `/inscription` | Inscription (adresse e-mail et mot de passe) : connexion automatique, message « Compte créé » et redirection vers `/conversion` | RFL-26 |
| `/connexion` | Connexion ; « Identifiants invalides » en cas d'échec, puis redirection vers `/conversion` | RFL-26 |
| `/conversion` | Conversion (réservée aux utilisateurs connectés : sinon redirection vers `/connexion`) : montant, devises source et cible, bouton d'inversion ; affiche le montant converti, le taux et sa date | RFL-26, RFL-27 |
| `/deconnexion` | Déconnexion, en `POST` seulement (bouton « Se déconnecter » du menu), puis redirection vers `/connexion` | RFL-26 |
| `/historique` | Historique de mes conversions (réservé aux utilisateurs connectés), de la plus récente à la plus ancienne, 10 par page : date en heure de Paris, montants source et converti, taux, date du taux. Paramètres GET facultatifs `page`, `source` et `target` (devises, filtres conservés par les liens Précédent / Suivant). Sans conversion : lien vers `/conversion`. Paramètre invalide : message et `400` | RFL-28 |

L'historique envoie la même query que `GET /api/v1/conversions`, `ListConversions`, sur le bus de queries : mêmes règles de validation et de pagination (voir [Historique des conversions](#historique-des-conversions)). Montants et taux, des chaînes exactes, sont affichés au format français par les filtres Twig `fr_decimal` (virgule, espace insécable entre les milliers, décimales inchangées) et `fr_rate` (au moins 4 décimales, jamais tronqué), sans passer par un `float`.

Le front a son propre firewall, `main`, **en session** avec jetons CSRF (inscription, connexion, déconnexion) et limitation des échecs de connexion dans Redis ; l'API garde le sien, `api`, en JWT. Les deux partagent le même provider d'utilisateurs et les mêmes cas d'usage : un compte créé sur le front se connecte à l'API, et inversement. L'inscription envoie la même commande, `RegisterUser`, sur le bus de commandes ([ADR 0020](docs/adr/0020-deux-firewalls-session-et-jwt.md)). Les messages des composants Symfony (validation, sécurité) sont en français sur le front, en anglais dans l'API.

La page de conversion envoie la même commande que `POST /api/v1/conversions`, `ConvertCurrencyCommand`, sur le même bus de commandes, avec l'utilisateur de la session ; les devises proposées viennent de la query `ListCurrencies` (bus de queries). Aucun appel HTTP interne, aucune règle de conversion ni de validation dans le front ([ADR 0021](docs/adr/0021-echecs-de-conversion-lus-par-le-front.md)) :

- **Saisie** : le montant est un champ texte, jamais un nombre ; la virgule décimale est acceptée (« 12,50 »). Les refus du cas d'usage s'affichent en français sous le champ concerné (« Le montant doit être strictement positif. »).
- **Affichage** : filtres Twig de [DecimalExtension](src/UI/Web/Twig/DecimalExtension.php), qui réécrivent la chaîne décimale sans float : `fr_decimal` (« 108.50 » → « 108,50 », espace insécable entre les milliers) et `fr_rate` (au moins 4 décimales : « 1.085 » → « 1,0850 », jamais tronqué ni arrondi au-delà). L'API et la base gardent le taux tel que publié.
- **Inversion** : le contrôleur Stimulus `swap` ([assets/controllers/swap_controller.js](assets/controllers/swap_controller.js)) échange les deux devises sans rechargement ; sans JavaScript, le bouton reste caché et le formulaire fonctionne.
- **Taux indisponibles** (ni Frankfurter ni cache) : « Les taux de change sont momentanément indisponibles. Réessayez dans quelques instants. » (statut 503), jamais une erreur 500.

## Tests

Les tests tournent dans le conteneur `php` (`make test`, ou `make qa` pour l'ensemble des contrôles). Les tests d'intégration et fonctionnels utilisent une base dédiée, `rateflow_test`, sur le même serveur PostgreSQL que la base de développement `rateflow`, qu'ils ne modifient jamais (suffixe `_test` de l'environnement `test`, [config/packages/doctrine.yaml](config/packages/doctrine.yaml)).

`make test-db` crée cette base si elle n'existe pas et lui applique les migrations. `make test-integration` et `make test-functional` (donc `make test` et `make qa`) l'appellent d'abord : rien à lancer à la main, même après une nouvelle migration.

Routes :

| Méthode | Route | Rôle | Ticket |
|---|---|---|---|
| `POST` | `/api/v1/register` | Inscription (`{"email": "...", "password": "..."}`) : `201` avec `id` et `email` | RFL-8 |
| `POST` | `/api/v1/login` | Connexion (`{"email": "...", "password": "..."}`) : `200` avec `token` (access token JWT) et `refresh_token` | RFL-9 |
| `POST` | `/api/v1/token/refresh` | Nouvel access token (`{"refresh_token": "..."}`) : `200` avec `token` et un nouveau `refresh_token`, l'ancien étant invalidé | RFL-9 |
| `POST` | `/api/v1/logout` | Déconnexion (access token et `{"refresh_token": "..."}`) : `204`, le refresh token est invalidé ; `204` aussi s'il est inconnu ou déjà invalidé, `400` s'il manque | RFL-10 |
| `GET` | `/api/v1/me` | Utilisateur connecté : `200` avec `id` et `email` | RFL-9 |
| `GET` | `/api/v1/currencies` | Devises proposées à la conversion, triées par code : `200` avec une collection JSON-LD dont chaque membre a un `code` et un `name`, sans pagination. Paramètre facultatif `search` (voir [Liste des devises](#liste-des-devises)) | RFL-13 |
| `POST` | `/api/v1/conversions` | Conversion d'un montant (`{"amount": "100", "source": "EUR", "target": "USD"}`) : `200` avec `amount`, `currency`, `rate`, `rateDate`, `source` et `target` (voir [Conversion](#conversion)) | RFL-14 |
| `GET` | `/api/v1/conversions` | Historique des conversions de l'utilisateur connecté, de la plus récente à la plus ancienne : `200` avec une collection JSON-LD paginée. Paramètres facultatifs `page`, `itemsPerPage`, `source`, `target`, `from`, `to` (voir [Historique des conversions](#historique-des-conversions)) | RFL-16 |

## Couverture

`make coverage` (pile démarrée) lance les suites unit, integration et functional avec PCOV, affiche la couverture de lignes de chaque couche et échoue si l'une passe sous son seuil, fixé dans [config/coverage-thresholds.php](config/coverage-thresholds.php) :

| Couche | Seuil |
|---|---|
| Domain | 95 % |
| Application | 95 % |
| Infrastructure | 90 % |
| UI | 95 % |

Rapport HTML : `var/coverage/html/index.html` (Clover : `var/coverage/clover.xml`). En CI, le job `coverage` publie ce dossier en artefact `coverage`.

## Authentification

Toutes les routes sous `/api/v1` exigent un access token, sauf `register`, `login`, `token/refresh` et la documentation (`docs`, ainsi que le point d'entrée `/api/v1` et les contextes JSON-LD d'API Platform, en lecture seule) ; `/health` est hors de l'API. Le token s'envoie dans l'en-tête `Authorization: Bearer <token>` :

```bash
curl -s -X POST http://localhost:8080/api/v1/login -H 'Content-Type: application/json' \
    -d '{"email": "alice@example.com", "password": "..."}'
curl -s http://localhost:8080/api/v1/me -H "Authorization: Bearer $TOKEN"
```

- **Access token** : JWT signé en RS256, valable 15 minutes, sans état côté serveur.
- **Refresh token** : opaque, stocké en base sous forme d'empreinte SHA-256 (table `refresh_tokens`), valable 30 jours et à usage unique : chaque appel à `/api/v1/token/refresh` le remplace par un nouveau, et le réutiliser donne une `401`.
- **Déconnexion** : `POST /api/v1/logout` invalide le refresh token envoyé (celui de la session courante ; les autres sessions restent ouvertes). L'access token, sans état, reste valable jusqu'à son expiration (15 minutes au plus) : le client doit l'oublier.

```bash
curl -s -X POST http://localhost:8080/api/v1/logout -H "Authorization: Bearer $TOKEN" \
    -H 'Content-Type: application/json' -d "{\"refresh_token\": \"$REFRESH_TOKEN\"}"
```

Choix et alternatives : [ADR 0009](docs/adr/0009-jwt-sans-etat-refresh-token.md).

Versioning : toutes les routes sont préfixées par `/api/v1` ; les évolutions incompatibles seront publiées sous `/api/v2`.

## Limitation de débit

Deux limites, comptées dans Redis (pool `cache.rate_limiter`) et donc partagées par toutes les instances de l'application ([ADR 0017](docs/adr/0017-limitation-de-debit.md)) ; valeurs dans [config/packages/rate_limiter.yaml](config/packages/rate_limiter.yaml) :

| Route | Limite | Clé |
|---|---|---|
| `POST /api/v1/conversions` | 60 requêtes par minute, fenêtre glissante | utilisateur authentifié (pas l'IP) |
| `POST /api/v1/login` | 5 tentatives par minute (fenêtre fixe), remises à zéro par une connexion réussie ; 25 par minute pour une même IP | adresse + IP |

Au-delà, la requête est refusée avant tout traitement (aucune conversion faite ni enregistrée, mot de passe non vérifié) : `429` Problem Details avec l'en-tête `Retry-After` (secondes avant de réessayer ; arrondi à la minute supérieure pour la connexion).

```http
HTTP/1.1 429 Too Many Requests
Content-Type: application/problem+json
Retry-After: 42
RateLimit-Limit: 60
RateLimit-Remaining: 0
RateLimit-Reset: 42

{"type": "about:blank", "title": "Too Many Requests", "status": 429, "detail": "Too many conversion requests. Retry after the delay given by the Retry-After header."}
```

Toute réponse de `POST /api/v1/conversions` (`200`, `422`, `429`…) porte les en-têtes :

| En-tête | Valeur |
|---|---|
| `RateLimit-Limit` | Requêtes permises par fenêtre (60) |
| `RateLimit-Remaining` | Requêtes encore permises |
| `RateLimit-Reset` | Secondes avant qu'une requête soit de nouveau acceptée : `0` tant qu'il en reste, égal à `Retry-After` sur une `429` |

Si Redis est indisponible, les requêtes passent sans limite plutôt que d'échouer. Pour remettre les compteurs à zéro : `docker compose exec php bin/console cache:pool:clear cache.rate_limiter`. En environnement `test`, les limites sont relevées ; les tests de la limitation (`tests/Functional/RateLimitTest.php`) rétablissent celles de production.

## Format des erreurs

Les erreurs de l'API suivent le format Problem Details ([RFC 7807](https://www.rfc-editor.org/rfc/rfc7807), mise à jour par la [RFC 9457](https://www.rfc-editor.org/rfc/rfc9457)), avec le Content-Type `application/problem+json` :

```json
{
    "type": "about:blank",
    "title": "Not Found",
    "status": 404,
    "detail": "The requested resource was not found."
}
```

Toute `401` (token absent, invalide ou expiré, identifiants ou refresh token refusés) suit ce format, avec un `detail` fixe par cas. Des identifiants refusés donnent toujours `Invalid credentials.`, que l'adresse existe ou non.

Trop d'échecs de connexion donnent une `429` au même format (et non une `401`), avec `Retry-After` (voir [Limitation de débit](#limitation-de-débit)).

Pour une erreur serveur (5xx), `detail` reste générique (`An unexpected error occurred.`) hors mode debug : aucun message interne ni trace n'est exposé. Pour un 404, `detail` est toujours `The requested resource was not found.` : le message de routage Symfony n'est pas exposé. Les en-têtes portés par l'exception (`Retry-After`, `WWW-Authenticate`…) sont conservés.

Règle : le Domain lève des exceptions métier sans rien savoir de HTTP ; la couche UI les traduit. Chaque ticket déclare le statut de ses exceptions dans la clé `exception_to_status` de [config/packages/api_platform.yaml](config/packages/api_platform.yaml).

Pour des données invalides (422), le membre `violations` cible chaque champ en erreur, au format des erreurs de validation d'API Platform ; `detail` les reprend, une par ligne :

```json
{
    "type": "about:blank",
    "title": "Unprocessable Content",
    "status": 422,
    "detail": "email: This email address is already used.",
    "violations": [
        {"propertyPath": "email", "message": "This email address is already used.", "code": "7c3e2a1d-5f4b-4c8e-9a6d-1b2c3d4e5f60"}
    ]
}
```

Les contrôleurs Symfony hors API Platform (par exemple `POST /api/v1/register`) traduisent eux-mêmes les exceptions du Domain en violation du champ concerné.

Statuts couverts à terme :

| Statut | Cas | Ticket |
|---|---|---|
| 404 | Route ou ressource inconnue | RFL-18 |
| 422 | Données invalides (inscription, conversion) | RFL-8, RFL-14 |
| 401 | Authentification JWT absente ou invalide | RFL-9 |
| 429 | Limite de requêtes dépassée (conversions, échecs de connexion), avec `Retry-After` | RFL-19 |
| 422 | Devise non cotée par le fournisseur de taux (`UnsupportedCurrency`) | RFL-12 |
| 503 | Aucun taux disponible : Frankfurter indisponible et aucun dernier taux connu (`ExchangeRateUnavailable`) | RFL-11, RFL-12 |
| 422 | Paramètre `search` de la liste des devises de plus de 50 caractères | RFL-13 |
| 503 | Liste des devises indisponible : Frankfurter indisponible et aucune dernière liste connue (`CurrencyCatalogUnavailable`) | RFL-13 |
| 422 | Conversion : montant ou devise refusés, une violation par champ (`amount`, `source`, `target`) | RFL-14 |

## Taux de change

Les taux viennent de l'API v2 de [Frankfurter](https://frankfurter.dev) (`GET /v2/rate/{base}/{quote}`), via le client HTTP `frankfurter.client` ([config/packages/framework.yaml](config/packages/framework.yaml)) : 2 s d'inactivité au plus, 5 s au total, sans nouvelle tentative.

Chaque requête porte `providers=ecb`, ajouté par les adaptateurs (`FrankfurterApi::QUERY`) et non configurable : seuls les taux de référence officiels de la BCE sont servis. Sans ce paramètre, la v2 renverrait une moyenne de 112 sources, arrondie par Frankfurter et mise à jour tout au long de la journée, ce qui casserait la précision ([ADR 0010](docs/adr/0010-precision-des-taux-de-change.md)) et l'expiration du cache à 16:30 ([ADR 0011](docs/adr/0011-cache-des-taux-et-repli.md)). Choix et alternatives : [ADR 0013](docs/adr/0013-frankfurter-api-v2-taux-bce.md).

Une devise que la BCE ne cote pas (`404`), un code que Frankfurter ne connaît pas (`422 invalid currency`) ou une réponse sans taux (`[]`) donnent `UnsupportedCurrency` (422) ; toute autre erreur donne `ExchangeRateUnavailable` (503, ou repli sur le dernier taux connu).

| Variable | Rôle | Valeur par défaut |
|---|---|---|
| `FRANKFURTER_BASE_URI` | URL de base de l'API v2, barre finale comprise | `https://api.frankfurter.dev/v2/` (`.env`, et `docker/prod/env.local.php` en production) |

En test, aucun client HTTP n'appelle le réseau : les réponses sont simulées (`framework.http_client.mock_response_factory`), à partir de réponses réelles de la v2 (`tests/Fixtures/Frankfurter`). Un test (`FrankfurterApiVersionTest`) échoue si une URL de la v1, dépréciée, réapparaît dans la configuration ou les adaptateurs, ou si une requête n'est plus restreinte à la BCE.

### Cache des taux

Les taux passent par un cache Redis, le pool `cache.exchange_rates` ([config/packages/cache.yaml](config/packages/cache.yaml), `REDIS_URL`), qui garde deux entrées par paire ([ADR 0011](docs/adr/0011-cache-des-taux-et-repli.md)) :

- **frais** : valable jusqu'à la prochaine publication de la BCE, à 16:30 heure de Francfort (le jour même avant 16:30, sinon le lendemain). Pendant ce temps, Frankfurter n'est pas appelé ;
- **dernier connu** : réécrit à chaque réponse de Frankfurter et conservé 7 jours. Il n'est servi que si Frankfurter est indisponible, avec la date d'origine du taux.

Si Frankfurter est indisponible et qu'aucun dernier taux n'est connu, la réponse est une 503 Problem Details. Une devise que Frankfurter ne cote pas n'est jamais servie depuis le cache ni mise en cache. Seules des chaînes sont stockées (devises, taux exact, date). Une panne de Redis n'empêche pas d'obtenir un taux : le cache se comporte comme s'il était vide, et la connexion abandonne après 0,5 s.

Pour vider le cache des taux (et celui de la liste des devises, dans le même pool) : `docker compose exec php bin/console cache:pool:clear cache.exchange_rates`.

### Liste des devises

`GET /api/v1/currencies` (access token requis) renvoie les devises que la BCE publie encore selon Frankfurter (`GET /v2/currencies?providers=ecb`), triées par code, au format JSON-LD d'API Platform :

```bash
curl -s 'http://localhost:8080/api/v1/currencies?search=dol' -H "Authorization: Bearer $TOKEN"
```

```json
{
    "@context": "/api/v1/contexts/Currency",
    "@id": "/api/v1/currencies",
    "@type": "Collection",
    "totalItems": 6,
    "member": [
        {"@type": "Currency", "code": "AUD", "name": "Australian Dollar"},
        {"@type": "Currency", "code": "CAD", "name": "Canadian Dollar"}
    ]
}
```

(extrait : `member` contient ici les six devises dont le nom contient « dollar »)

- `search` (facultatif) : texte cherché dans le code ou le nom, sans tenir compte de la casse ni des blancs qui l'entourent (`dol`, `usd`, `króna`…). Absent ou vide : toutes les devises. Plus de 50 caractères, ou valeur qui n'est pas une chaîne : `422` Problem Details avec une violation ciblant `search`.
- La liste passe par le même pool Redis que les taux, en deux entrées : **fraîche** pendant 24 h (Frankfurter n'est pas appelé), **dernière connue** pendant 7 jours, servie seulement si Frankfurter est indisponible. Sans l'une ni l'autre : `503` Problem Details.
- Les noms sont ceux de Frankfurter, en anglais. Une devise que le domaine ne reconnaît pas comme en circulation (ISO 4217) est écartée.
- Frankfurter liste aussi les devises que la BCE ne publie plus (CYP, EEK, RUB…). Ne sont gardées que les entrées de type `currency` dont `end_date` est la plus grande de la liste, c'est-à-dire la date de la dernière publication BCE. On ne la compare pas à la date du jour : le week-end, la dernière publication date du vendredi ([ADR 0013](docs/adr/0013-frankfurter-api-v2-taux-bce.md)).

La requête passe par le bus de queries synchrone de Symfony Messenger (`query.bus`, [ADR 0012](docs/adr/0012-messenger-bus-de-queries.md)).

### Conversion

`POST /api/v1/conversions` (access token requis) convertit un montant au taux de change le plus récent :

```bash
curl -s -X POST http://localhost:8080/api/v1/conversions -H "Authorization: Bearer $TOKEN" \
    -H 'Content-Type: application/json' -d '{"amount": "100", "source": "EUR", "target": "USD"}'
```

```json
{"amount": "108.50", "currency": "USD", "rate": "1.085", "rateDate": "2026-12-01", "source": "EUR", "target": "USD"}
```

- `amount` est une **chaîne** décimale (`"100"`, `"12.50"`) : un nombre JSON (`100`) est refusé (`422`, `This value should be of type string.`), car un float perdrait la valeur exacte. Il doit être strictement positif, avoir au plus le nombre de décimales de la devise source (`"100.123"` EUR est refusé, jamais arrondi) et ne pas dépasser `1000000000` ([ADR 0014](docs/adr/0014-bus-de-commandes-et-d-evenements.md)).
- `source` et `target` : codes ISO 4217 en majuscules, parmi les devises de `GET /api/v1/currencies`. Sinon : `422` avec une violation ciblant le champ.
- Réponse : montant converti (`amount`, dans la devise `currency`, la devise cible), arrondi au demi pair à la précision de la devise cible ; `rate` est le taux exact appliqué, jamais arrondi, et `rateDate` sa date. Montants et taux sont des chaînes.
- `source` égale à `target` : taux `"1"`, daté du jour, sans appel à Frankfurter.
- Taux indisponible (Frankfurter indisponible et aucun dernier taux connu) : `503` Problem Details ; paire que la BCE ne cote pas : `422`.
- Au plus 60 requêtes par minute et par utilisateur : au-delà, `429` avec `Retry-After` ; chaque réponse porte `RateLimit-Limit`, `RateLimit-Remaining` et `RateLimit-Reset` (voir [Limitation de débit](#limitation-de-débit)).
- Chaque conversion réussie est enregistrée dans l'historique de l'utilisateur, table `conversions` (RFL-15), consultable par `GET /api/v1/conversions` (RFL-16). La réponse reste `200`, sans en-tête `Location`, même si cet enregistrement échoue : l'échec est seulement journalisé (niveau `error`).

La conversion passe par le bus de commandes synchrone (`command.bus`), qui rend son résultat ; chaque conversion réussie publie l'événement `ConversionPerformed` sur `event.bus` ([ADR 0014](docs/adr/0014-bus-de-commandes-et-d-evenements.md)). Son écouteur `RecordConversionOnConversionPerformed` l'enregistre dans l'historique, montants et taux en `NUMERIC` ([ADR 0015](docs/adr/0015-historique-des-conversions-sur-evenement.md)).

### Historique des conversions

`GET /api/v1/conversions` (access token requis) renvoie les conversions de l'utilisateur du token, et seulement les siennes, de la plus récente à la plus ancienne, au format JSON-LD d'API Platform :

```bash
curl -s 'http://localhost:8080/api/v1/conversions?page=2&itemsPerPage=10' \
    -H 'Accept: application/ld+json' -H "Authorization: Bearer $TOKEN"
```

```json
{
    "@context": "/api/v1/contexts/Conversion",
    "@id": "/api/v1/conversions",
    "@type": "Collection",
    "totalItems": 25,
    "member": [
        {
            "@type": "Conversion",
            "id": "9fe946a8-e08d-497c-837f-62212ab548c0",
            "sourceAmount": "1500.00",
            "source": "EUR",
            "convertedAmount": "1627.50",
            "target": "USD",
            "rate": "1.085",
            "rateDate": "2026-11-19",
            "performedAt": "2026-11-20T10:15:00+00:00"
        }
    ],
    "view": {
        "@id": "/api/v1/conversions?itemsPerPage=10&page=2",
        "@type": "PartialCollectionView",
        "first": "/api/v1/conversions?itemsPerPage=10&page=1",
        "last": "/api/v1/conversions?itemsPerPage=10&page=3",
        "previous": "/api/v1/conversions?itemsPerPage=10&page=1",
        "next": "/api/v1/conversions?itemsPerPage=10&page=3"
    }
}
```

(extrait : `member` contient ici dix conversions ; la réponse porte aussi le gabarit de recherche Hydra `search`)

- `page` (1 par défaut) et `itemsPerPage` (30 par défaut, **100 au plus**). `totalItems` compte les conversions retenues, toutes pages confondues ; une page au-delà de la dernière est vide.
- `source` et `target` : codes ISO 4217 des devises source et cible, comparés à l'identique (`EUR`, pas `eur`). Une devise inconnue ou absente du catalogue donne simplement une liste vide.
- `from` et `to` : jours `YYYY-MM-DD`, **tous deux inclus**, en heure de Paris (`Europe/Paris`, heure d'été comprise ; paramètre `app.conversion_history.timezone`). `from=2026-11-01&to=2026-11-15` retient les conversions faites du 01/11 à 00:00 au 16/11 à 00:00 exclu, heure de Paris : une conversion du 15/11 à 23:30 est retenue, une du 16/11 à 00:30 ne l'est pas.
- `page` ou `itemsPerPage` qui n'est pas un entier dans ses bornes, date invalide ou inexistante, `from` postérieur à `to` : `422` Problem Details avec une violation par paramètre refusé.
- Chaque conversion : `sourceAmount` et `convertedAmount` à la précision de leur devise, `rate` exact, tous en **chaînes** ; `rateDate` ; `performedAt`, instant de la conversion en UTC. Les conversions n'ont pas d'`@id` : aucune route ne sert une conversion seule.
- L'utilisateur est toujours celui du token : aucun paramètre ne permet de lire l'historique d'un autre.

La requête passe par le bus de queries (`query.bus`) ; la lecture est faite en SQL par Doctrine DBAL, séparée de l'écriture, sur l'index `(user_id, performed_at DESC)` ([ADR 0016](docs/adr/0016-lecture-de-l-historique-des-conversions.md)).

## Journaux et corrélation

Chaque requête HTTP porte un identifiant de corrélation ([ADR 0019](docs/adr/0019-journaux-json-et-correlation.md)) : l'en-tête `X-Request-Id` reçu s'il est valide (lettres, chiffres, `.`, `_`, `-`, 128 caractères au plus, commençant par une lettre ou un chiffre), sinon un UUID généré. Il est renvoyé dans l'en-tête `X-Request-Id` de **toute** réponse, erreurs Problem Details comprises, et ajouté à chaque ligne de journal écrite pendant la requête (`extra.request_id`). Donnez-le pour signaler un problème :

```bash
curl -si http://localhost:8080/api/v1/inexistant -H 'X-Request-Id: abc' | grep -i x-request-id
# X-Request-Id: abc
```

Les exceptions 4xx (401, 404, 405, 422, 429…) sont des erreurs du client, journalisées en `info` ; les 5xx restent en `critical`.

**Où lire les journaux**

| Environnement | Emplacement | Format |
|---|---|---|
| dev | `var/log/dev.log` (`docker compose exec php tail -f var/log/dev.log`) | texte, `{"request_id":"…"}` en fin de ligne |
| test | `var/log/test.log`, et en mémoire pour les tests (handler `captured`) | texte / JSON |
| prod | stderr du conteneur `app`, envoyé par le pilote awslogs d'ECS au groupe CloudWatch `/ecs/rateflow/app` (rétention 7 jours) | une ligne JSON par entrée |

Ligne réelle de l'environnement `prod` (`GET /api/v1/inexistant` avec `X-Request-Id: abc`, exception abrégée) :

```json
{"message":"Uncaught PHP Exception Symfony\\Component\\HttpKernel\\Exception\\NotFoundHttpException: \"No route found for \"GET http://localhost/api/v1/inexistant\"\" at RouterListener.php line 187","context":{"exception":{"class":"Symfony\\Component\\HttpKernel\\Exception\\NotFoundHttpException","…":"…"}},"level":200,"level_name":"INFO","channel":"request","datetime":"2026-12-02T05:01:31.769859+00:00","extra":{"request_id":"abc"}}
```

**Retrouver une requête dans CloudWatch Logs Insights** (console AWS, CloudWatch > Logs Insights, groupe `/ecs/rateflow/app`) : Logs Insights découvre les champs des lignes JSON, `extra.request_id` compris.

```
fields @timestamp, level_name, channel, message
| filter extra.request_id = "abc"
| sort @timestamp asc
```

Les erreurs serveur de la dernière heure, avec leur identifiant :

```
fields @timestamp, extra.request_id, message
| filter level >= 500
| sort @timestamp desc
```

En ligne de commande : `aws logs tail /ecs/rateflow/app --region eu-west-3 --since 15m --filter-pattern '{ $.extra.request_id = "abc" }'`. Les lignes non JSON du même groupe (journal d'accès de PHP-FPM) sont ignorées par ces filtres ; le journal d'accès de nginx est dans `/ecs/rateflow/web`.

**Adresse du client** : derrière l'ALB, Symfony lit `X-Forwarded-For`, `-Proto` et `-Port` seulement si la requête vient d'un proxy de confiance, variable `TRUSTED_PROXIES` (vide en local ; bloc CIDR du VPC en production, posé par la définition de tâche).

## Décisions d'architecture

Les choix structurants sont consignés sous forme d'ADR dans [docs/adr/](docs/adr/) : architecture hexagonale et DDD léger, usage de brick/money dans le domaine, bus de queries, de commandes et d'événements Messenger…

## Intégration continue

Le workflow GitHub Actions [CI](.github/workflows/ci.yml) s'exécute sur chaque pull request vers `main` et sur chaque push sur `main`. Ses jobs s'enchaînent ainsi :

1. `quality` : PHP-CS-Fixer (vérification seule) puis PHPStan ;
2. `architecture` : règles Deptrac ;
3. `unit` : tests unitaires ;
4. `integration`, `functional` et `coverage`, en parallèle, avec PostgreSQL 16 et Redis 7 : tests d'intégration, tests fonctionnels puis scénarios Behat, couverture par couche (voir [Couverture](#couverture)).

Chaque job ne démarre que si le précédent a réussi. Le job `terraform` (format, validation et TFLint du code d'infrastructure, sans identifiant AWS) tourne en parallèle, indépendamment des autres.

Sur un push vers `main`, le job `deploy` déploie ensuite la nouvelle version sur AWS (environnement GitHub `production`, identifiants temporaires par OIDC, aucune clé stockée) : voir [Déploiement](#déploiement).

## Déploiement

L'infrastructure AWS (ECS Fargate, ALB, RDS PostgreSQL, ElastiCache Redis) est décrite avec Terraform dans [infra/](infra/README.md), qui détaille l'ordre des commandes, la vérification et la destruction de l'environnement, ainsi que son coût.

Une fois l'environnement créé, chaque commit sur `main` est déployé automatiquement : images poussées dans ECR, migrations dans une tâche ponctuelle, mise à jour du service ECS, puis vérification de `/health` ([ADR 0007](docs/adr/0007-deploiement-continu.md)). Si l'environnement est détruit, le déploiement est ignoré.
