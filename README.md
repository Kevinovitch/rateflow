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

Versioning : toutes les routes sont préfixées par `/api/v1` ; les évolutions incompatibles seront publiées sous `/api/v2`.

## Intégration continue

Le workflow GitHub Actions [CI](.github/workflows/ci.yml) s'exécute sur chaque pull request vers `main` et sur chaque push sur `main`. Ses jobs s'enchaînent ainsi :

1. `quality` : PHP-CS-Fixer (vérification seule) puis PHPStan ;
2. `architecture` : règles Deptrac ;
3. `unit` : tests unitaires et couverture du domaine (95 % minimum) ;
4. `integration` et `functional`, en parallèle, avec PostgreSQL 16 et Redis 7 : tests d'intégration, tests fonctionnels puis scénarios Behat.

Chaque job ne démarre que si le précédent a réussi.
