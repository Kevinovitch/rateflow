# 0013. API v2 de Frankfurter, restreinte aux taux de la BCE

## Statut

Accepté (RFL-48).

## Contexte

L'API v1 de Frankfurter, utilisée par `FrankfurterExchangeRateProvider` (`/v1/latest`, RFL-11) et `FrankfurterCurrencyCatalog` (`/v1/currencies`, RFL-13), est dépréciée : ses réponses portent `deprecation: @1779103800` (18 mai 2026) et `link: <…/v2/…>; rel="successor-version"`. Elle reste servie sans date de fin.

La v2 ne se contente pas de changer la forme des réponses. Par défaut, elle sert un **mélange de 112 sources** (« blended rates are Frankfurter's own calculation, not an official fixing ») : les taux sont arrondis selon leur grandeur (5 chiffres significatifs jusqu'à 1, etc.), mis à jour tout au long de la journée et révisables 1 à 2 jours ouvrés après coup, week-ends compris. La liste des devises compte 200 entrées, dont des cryptoactifs et des métaux. Le 1er décembre 2026, EUR→USD valait 1.0908 avec le mélange et 1.0907 pour la BCE.

Ce mélange casse deux décisions : l'[ADR 0010](0010-precision-des-taux-de-change.md), qui veut les chiffres publiés et non des chiffres arrondis par un tiers, et l'[ADR 0011](0011-cache-des-taux-et-repli.md), dont l'entrée « frais » expire à 16:30 Europe/Berlin, après la publication de la BCE.

## Décision

- **API v2, restreinte à la BCE** : chaque requête porte `providers=ecb` (`FrankfurterApi::QUERY`). Le paramètre est imposé par le code, non configurable : le changer change le sens des données. `FRANKFURTER_BASE_URI` vaut par défaut `https://api.frankfurter.dev/v2/`.
- **Taux** : `GET /v2/rate/{base}/{quote}?providers=ecb`, objet unique `{"date","base","quote","rate"}`, relu par `PairRateResponse` (qui remplace `LatestRatesResponse`). Le champ `rate` est relu tel qu'il est écrit, sans `float` : le principe de l'ADR 0010 ne change pas. Sur les réponses réelles, taux et date sont ceux de la BCE (`eurofxref-daily.xml` : `time='2026-12-01'`, USD `1.0907`), à l'identique de la v1. L'ADR 0011 s'applique donc sans modification.
- **Erreurs** : `404` (devise que la BCE ne cote pas ou plus), `422` dont le message commence par `invalid currency` (code que Frankfurter ignore) et une réponse `200` réduite à `[]` donnent `UnsupportedCurrency`. Tout le reste donne `ExchangeRateUnavailable`, y compris un `422` d'une autre nature et un objet incomplet. Aucune exception HTTP ne sort de l'adaptateur.
- **Devises** : `GET /v2/currencies?providers=ecb` liste toutes les devises que la BCE a publiées depuis 1999, chacune avec la date de son dernier taux (`end_date`). Sont gardées les entrées de `type` `currency` dont `end_date` est **la plus grande de la liste**, c'est-à-dire la date de la dernière publication BCE. CYP, EEK, RUB, etc. sont écartées et il reste exactement les 30 devises de la v1. Une liste vide ou sans devise retenue rend la liste indisponible (`CurrencyCatalogUnavailable`).
- **Garde-fou** : `FrankfurterApiVersionTest` échoue si une URL de la v1 réapparaît dans `.env*`, la configuration de production, `framework.yaml`, `services.yaml` ou les adaptateurs, si une valeur par défaut ne pointe plus vers la v2, ou si un appel au client ne porte pas `providers=ecb`.

## Alternatives

- **Taux mélangés par défaut** : plus de devises (219) et des taux le week-end. Mais ce sont des valeurs calculées par Frankfurter, arrondies, publiées à toute heure et révisables : il faudrait réécrire les ADR 0010 et 0011 et revoir le catalogue (cryptoactifs, métaux). C'est un autre produit, hors du périmètre d'une migration.
- **Rester en v1** : aucun travail immédiat et la v1 « remains available indefinitely ». Mais elle est dépréciée, ne recevra plus d'évolution, et chaque réponse le signale. Migrer maintenant, à données égales, est moins coûteux que dans l'urgence.
- **`/v2/rates?base=&quotes=`** au lieu de `/v2/rate/{base}/{quote}` : la réponse est une liste, vide pour une devise non cotée. L'objet unique est plus simple à valider, et la liste vide reste traitée par précaution.
- **Filtrer les devises sur la date du jour** : le week-end et les jours fériés, la dernière publication est plus ancienne et la liste serait vide. **Croiser avec `/v2/providers/ecb`** : un second appel pour la même information.

## Conséquences

- Les taux, leur précision, leur date et la liste des devises sont les mêmes qu'en v1. Ports, cache, endpoints et statuts HTTP sont inchangés.
- Le paramètre `providers=ecb` est une dépendance au découpage des sources par Frankfurter : si la clé `ecb` disparaît, la v2 répond `404` pour les taux (traité comme `UnsupportedCurrency`) et `[]` pour la liste (traitée comme indisponible). Le comportement serait visible, mais un taux non coté et une source absente ne seraient plus distingués.
- Si la BCE cessait de publier une devise, celle-ci disparaîtrait de la liste dès la publication suivante.
- Les caches existants (`cache.exchange_rates`) restent lisibles : le format stocké ne change pas.
