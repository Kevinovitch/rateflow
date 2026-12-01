# 0011. Cache des taux de change et repli sur le dernier taux connu

## Statut

Accepté (RFL-12).

## Contexte

Frankfurter republie les taux de référence de la BCE une fois par jour ouvré, vers 16:00 heure de Francfort. Appeler l'API à chaque conversion est inutile entre deux publications, ralentit les réponses et expose chaque requête à une panne du fournisseur (l'adaptateur n'a ni nouvelle tentative ni délai long : 2 s d'inactivité, 5 s au total, RFL-11). Le port `ExchangeRateProvider` et le domaine ne doivent rien savoir d'un cache ([ADR 0003](0003-ports-et-doublures-en-memoire.md)).

## Décision

- **Décorateur du port** : `CachedExchangeRateProvider` (`src/Infrastructure/ExchangeRate/Cache`) implémente `ExchangeRateProvider` et décore l'adaptateur Frankfurter (`#[AsDecorator]`). Le port résout vers lui ; port, domaine et adaptateur sont inchangés. Il passe le test de contrat du port.
- **Cache en lecture, deux entrées par paire**, dans un pool dédié `cache.exchange_rates` sur Redis :
  - **« frais »** : valable jusqu'à la prochaine publication BCE, **16:30 Europe/Berlin** (le jour même si l'heure n'est pas atteinte, sinon le lendemain ; marge d'une demi-heure après la publication), calculée avec le port `Clock`. Tant qu'elle existe, Frankfurter n'est pas appelé. La durée est passée au cache en secondes (relative) : Redis compare l'expiration à sa propre horloge.
  - **« dernier connu »** : réécrite à chaque succès, conservée **7 jours**, lue **uniquement en repli**.
- **Repli uniquement sur `ExchangeRateUnavailable`** : le dernier taux connu est servi **avec sa date d'origine**, ce qui permet à l'appelant de voir qu'il n'est pas du jour. Sans dernier taux connu, l'exception d'origine est relancée (503 Problem Details). `UnsupportedCurrency`, qui en hérite, est relancée telle quelle : ni repli ni écriture, puisque la source ne cote pas la paire.
- **Valeurs scalaires** : devises, taux en chaîne décimale exacte ([ADR 0010](0010-precision-des-taux-de-change.md)) et date (`Y-m-d\TH:i:s.u e`). Jamais d'objet sérialisé (une classe renommée rendrait le cache illisible) ni de `float`. Une entrée illisible est traitée comme absente.
- **Panne de Redis sans effet sur la récupération d'un taux** : les pools Symfony interceptent les erreurs de Redis, les journalisent et répondent comme un cache vide. La connexion du pool a des délais courts (0,5 s, `app.exchange_rates.redis_options`) : un Redis muet coûte au plus 2 s par récupération, au lieu des 30 s par défaut.
- **Statuts HTTP** déclarés dans `exception_to_status` (`config/packages/api_platform.yaml`), lus aussi par `ProblemDetailsExceptionListener` hors API Platform : `ExchangeRateUnavailable` → 503, `UnsupportedCurrency` → 422.

## Alternatives

- **TTL fixe** (par exemple 1 h ou 24 h) : trop court, il appelle Frankfurter pour rien entre deux publications ; trop long, il sert le taux de la veille pendant des heures après la publication. Caler l'expiration sur la publication donne les deux : un appel par jour et par paire, et le nouveau taux peu après sa parution.
- **Nouvelles tentatives (retry) sur Frankfurter** : allongent chaque requête pendant une panne, sans rien servir si la panne dure. Le dernier taux connu répond tout de suite, avec une date honnête.
- **Une seule entrée, longue, servie même expirée** (« stale-while-revalidate ») : mélange fraîcheur et repli dans une même durée de vie ; deux entrées gardent chacune une règle simple.
- **Pool `cache.app` partagé** : les taux y seraient vidés avec le reste du cache applicatif, et leur stockage (Redis) ne serait pas explicite.

## Conséquences

- Au plus un appel à Frankfurter par paire et par jour de publication en fonctionnement normal.
- Un taux récupéré juste après 16:30 alors que Frankfurter n'a pas encore publié reste en cache jusqu'au lendemain 16:30 : la marge de 30 minutes après la publication de 16:00 limite ce risque.
- Les week-ends et jours fériés, l'entrée « frais » expire quand même à 16:30 : un appel de plus par jour et par paire, qui renvoie le dernier taux publié.
- En repli, le taux peut avoir jusqu'à 7 jours ; sa date l'indique. Au-delà, le taux est indisponible (503).
- Changer l'heure de publication, la durée de repli ou le format stocké exige un nouvel ADR ; un changement de format doit garder les entrées existantes lisibles ou les traiter comme absentes.
