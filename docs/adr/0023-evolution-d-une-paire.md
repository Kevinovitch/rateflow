# 0023. Évolution d'une paire : série BCE de Frankfurter, cache d'une heure sans repli

## Statut

Accepté (RFL-31).

## Contexte

`GET /api/v1/rates/{from}/{to}/history?period=…` rend les taux d'une paire sur une période fermée (`1W`, `1M`, `3M`, `1Y`), un par jour ouvré. Les taux du jour ont déjà leur port (`ExchangeRateProvider`), leur cache et leur repli ([ADR 0011](0011-cache-des-taux-et-repli.md)) ; une série est une autre lecture, avec d'autres besoins de fraîcheur.

Constaté sur l'API réelle (`/v2/rates?base=EUR&quotes=USD&from=…&to=…&providers=ecb`, 2 décembre 2026) :

- la réponse est une liste `[{"date","base","quote","rate"}, …]`, un objet par jour de publication de la BCE, sans week-end ni jour férié ;
- quand `from` n'a pas de publication (un dimanche), Frankfurter ajoute **en tête le dernier taux publié avant `from`** (`from=2026-11-01` renvoie d'abord le 30 octobre) ;
- une devise que la BCE ne cote pas (KWD) ou plus (RUB) donne `200 []`, un code inconnu (CHE) `422 invalid currency`, comme pour `/v2/rate` ([ADR 0013](0013-frankfurter-api-v2-taux-bce.md)).

## Décision

- **Port du Domain `RateHistoryProvider`** (`ratesBetween(base, quote, premier jour, dernier jour)`), distinct d'`ExchangeRateProvider` : il rend une liste non vide d'`ExchangeRate` du plus ancien au plus récent. `Period` est un enum du Domain, liste fermée ; toute autre valeur lève `InvalidPeriod`.
- **La période se termine aujourd'hui, jour de Francfort** (fuseau des publications de la BCE, ADR 0011), et commence le même jour une semaine ou 1, 3, 12 mois plus tôt, bornes incluses ; un mois plus court ramène au dernier jour (31 mars → 28 février). Le jour est calculé par le handler `GetPairHistoryHandler` avec le port `Clock`, pas par l'adaptateur.
- **Adaptateur `FrankfurterRateHistoryProvider`** : `GET /v2/rates` avec `providers=ecb` (`FrankfurterApi::QUERY`, garde-fou de l'ADR 0013 étendu). **Les taux hors de la période sont écartés** : le taux antérieur ajouté par Frankfurter n'est pas un taux de la période. Chaque objet est relu par `PairRateResponse`, taux tel qu'écrit, sans `float` ([ADR 0010](0010-precision-des-taux-de-change.md)). Mêmes erreurs que pour le taux du jour : `404`, `422 invalid currency` et `[]` donnent `UnsupportedCurrency` (422) ; tout le reste, y compris une liste sans taux dans la période, `ExchangeRateUnavailable` (503).
- **Cache `CachedRateHistoryProvider`** : décorateur du port, même pool Redis `cache.exchange_rates`, une entrée par paire et par période (`history.EUR.USD.2026-11-02.2026-12-02`), **valable une heure, sans repli** : Frankfurter indisponible et entrée absente ou expirée donnent l'exception d'origine (503). Valeurs scalaires seulement (devises, dates `Y-m-d`, taux en chaîne). Le cache des taux du jour (`fresh.*`, `last_known.*`) ne change pas.
- **Contrôleur Symfony** (`App\UI\Http\PairHistoryController`), sur le modèle de `POST /api/v1/conversions` : GetPairHistory passe par le `query.bus`, les refus du handler deviennent un 422 Problem Details avec une violation par paramètre (`from`, `to`, `period`), documenté dans l'OpenAPI par `OpenApiFactory`.

## Alternatives

- **Réutiliser l'expiration à 16:30 de l'ADR 0011** : une série d'un an change d'un taux par jour ; la clé contient déjà les deux jours, donc une nouvelle journée crée une nouvelle entrée. Une heure borne le retard sur la publication du jour sans calcul d'horaire, au prix d'au plus un appel par heure, paire et période.
- **Repli sur la dernière série connue** : il faudrait garder des séries longtemps pour un usage graphique où une 503 franche, ponctuelle, est acceptable ; YAGNI tant qu'aucun besoin ne l'exige.
- **Garder le taux antérieur ajouté par Frankfurter** : le premier point serait daté hors de la période demandée, et `1W` commencerait parfois un jeudi de la semaine précédente.
- **Ressource API Platform** : l'URL à deux variables de chemin plus un paramètre obligatoire et la réponse JSON simple (non JSON-LD) se décrivent plus directement avec un contrôleur, comme la conversion.
- **Période calculée par l'adaptateur** : il lui faudrait une horloge, et le handler ne serait plus testable sur le choix des jours.

## Conséquences

- Au plus un appel à Frankfurter par paire, période et heure ; un nouveau taux apparaît au plus une heure après sa récupération par Frankfurter.
- Frankfurter en panne : 503 dès que l'entrée a expiré, sans dégradation vers des données anciennes.
- Ajouter une période (`5Y`…) est un changement de l'enum `Period` et de l'OpenAPI, qui la liste par `Period::values()` ; changer la durée ou ajouter un repli exige un nouvel ADR.
