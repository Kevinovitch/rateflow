# rateflow

[![CI](https://github.com/Kevinovitch/rateflow/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/Kevinovitch/rateflow/actions/workflows/ci.yml?query=branch%3Amain)

Currency converter web app &amp; REST API in PHP, with authentication, deployed on AWS

## Démarrage

Prérequis : Docker avec Compose v2.

```bash
make build
make up
make install
```

L'API est ensuite disponible sur http://localhost:8080/api/v1 :

- documentation Swagger UI : http://localhost:8080/api/v1/docs ;
- spécification OpenAPI (JSON) : http://localhost:8080/api/v1/docs.jsonopenapi.

Après le premier démarrage, et à chaque nouvelle migration, créer ou mettre à jour le schéma de la base :

```bash
docker compose exec php bin/console doctrine:migrations:migrate
```

## Tests

Les tests tournent dans le conteneur `php` (`make test`, ou `make qa` pour l'ensemble des contrôles). Les tests d'intégration et fonctionnels utilisent une base dédiée, `rateflow_test`, sur le même serveur PostgreSQL que la base de développement `rateflow`, qu'ils ne modifient jamais (suffixe `_test` de l'environnement `test`, [config/packages/doctrine.yaml](config/packages/doctrine.yaml)).

`make test-db` crée cette base si elle n'existe pas et lui applique les migrations. `make test-integration` et `make test-functional` (donc `make test` et `make qa`) l'appellent d'abord : rien à lancer à la main, même après une nouvelle migration.

Routes :

| Méthode | Route | Rôle | Ticket |
|---|---|---|---|
| `POST` | `/api/v1/register` | Inscription (`{"email": "...", "password": "..."}`) : `201` avec `id` et `email` | RFL-8 |

Versioning : toutes les routes sont préfixées par `/api/v1` ; les évolutions incompatibles seront publiées sous `/api/v2`.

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
| 429 | Limite de requêtes dépassée | RFL-19 |
| 503 | Fournisseur de taux (Frankfurter) indisponible | RFL-11 |

## Décisions d'architecture

Les choix structurants sont consignés sous forme d'ADR dans [docs/adr/](docs/adr/) : architecture hexagonale et DDD léger, usage de brick/money dans le domaine…

## Intégration continue

Le workflow GitHub Actions [CI](.github/workflows/ci.yml) s'exécute sur chaque pull request vers `main` et sur chaque push sur `main`. Ses jobs s'enchaînent ainsi :

1. `quality` : PHP-CS-Fixer (vérification seule) puis PHPStan ;
2. `architecture` : règles Deptrac ;
3. `unit` : tests unitaires et couverture du domaine (95 % minimum) ;
4. `integration` et `functional`, en parallèle, avec PostgreSQL 16 et Redis 7 : tests d'intégration, tests fonctionnels puis scénarios Behat.

Chaque job ne démarre que si le précédent a réussi. Le job `terraform` (format, validation et TFLint du code d'infrastructure, sans identifiant AWS) tourne en parallèle, indépendamment des autres.

Sur un push vers `main`, le job `deploy` déploie ensuite la nouvelle version sur AWS (environnement GitHub `production`, identifiants temporaires par OIDC, aucune clé stockée) : voir [Déploiement](#déploiement).

## Déploiement

L'infrastructure AWS (ECS Fargate, ALB, RDS PostgreSQL, ElastiCache Redis) est décrite avec Terraform dans [infra/](infra/README.md), qui détaille l'ordre des commandes, la vérification et la destruction de l'environnement, ainsi que son coût.

Une fois l'environnement créé, chaque commit sur `main` est déployé automatiquement : images poussées dans ECR, migrations dans une tâche ponctuelle, mise à jour du service ECS, puis vérification de `/health` ([ADR 0007](docs/adr/0007-deploiement-continu.md)). Si l'environnement est détruit, le déploiement est ignoré.
