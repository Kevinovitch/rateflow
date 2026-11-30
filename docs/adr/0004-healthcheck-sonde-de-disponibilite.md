# 0004. Healthcheck : une sonde de disponibilité

## Statut

Accepté (RFL-5, appliqué à RFL-20).

## Contexte

RateFlow sera déployé derrière un répartiteur de charge (ALB) qui interroge régulièrement chaque tâche et retire du trafic celles qui ne répondent pas correctement. Il faut décider ce que cette sonde vérifie : seulement que le processus PHP répond, ou aussi que les dépendances indispensables au service (PostgreSQL, Redis) sont joignables.

Sans base de données, RateFlow ne peut rien servir d'utile : ni authentification, ni historique, ni conversion enregistrée.

## Décision

- **`GET /health` est une sonde de disponibilité** (*readiness*) : elle exécute `SELECT 1` sur PostgreSQL et `PING` sur Redis, puis répond `200` si tout est `ok`, `503` sinon, avec le détail par dépendance : `{"status":"ok"|"fail","checks":{"database":"ok"|"fail","redis":"ok"|"fail"}}`.
- **Hors versioning et hors OpenAPI** : c'est un contrat d'exploitation, pas un contrat client. La route est une route Symfony simple (`App\UI\Http\HealthController`), en dehors de `/api/v1` ; l'écouteur Problem Details ne la traite donc pas.
- **Aucune fuite d'information** : le corps ne contient que `ok`/`fail` ; la cause d'un échec est journalisée (niveau `error`). Réponse `Cache-Control: no-store`.
- **Bornée dans le temps** : timeout de connexion de 2 s pour PostgreSQL (`PDO::ATTR_TIMEOUT`, `config/packages/doctrine.yaml`) et Redis, timeout de lecture de 2 s pour Redis, pour que la sonde réponde avant le délai du répartiteur même si une dépendance est injoignable.
- **Extensible sans toucher au contrôleur** : chaque vérification implémente le port `App\Application\Health\HealthCheck` (`name()`, `check()` qui ne lève jamais d'exception) ; les adaptateurs vivent dans `src/Infrastructure/Health` et sont étiquetés `app.health_check` par `config/services.yaml`.

## Alternatives

- **Sonde de vivacité seule** (*liveness* : le processus répond, sans regarder les dépendances) : elle laisserait l'ALB envoyer du trafic à des tâches incapables de le servir, qui répondraient en erreur 500 au lieu d'être signalées ; elle ne permet pas non plus de détecter une tâche dont la configuration de connexion est fausse (mauvais secret, mauvais hôte) lors d'un déploiement, que l'ALB doit refuser de mettre en service. Le cas qu'elle traite (processus bloqué) est déjà couvert : une tâche figée ne répond pas non plus à `/health`.
- **Deux routes `/health/live` et `/health/ready`** : utile avec un orchestrateur qui distingue les deux (Kubernetes) ; l'ALB et ECS n'exploitent qu'une sonde HTTP, la seconde n'aurait pas de consommateur.
- **Exposer la sonde sous `/api/v1`** : elle changerait d'URL à chaque version majeure de l'API et apparaîtrait dans la documentation client.

## Conséquences

- **Contrepartie assumée** : si la base tombe, toutes les tâches deviennent `503` et l'ALB les retire toutes ; le service répond alors par une erreur du répartiteur plutôt que par une erreur applicative. C'est acceptable parce que l'application est inutile sans base : la panne est la même, seule sa forme change, et le retour est automatique dès que la base revient.
- Redis suit la même règle tant qu'il est indispensable ; s'il devient un cache optionnel (repli possible sans lui), sa vérification devra sortir de la sonde ou ne plus la faire échouer, par un nouvel ADR.
- Chaque appel ouvre une connexion Redis et sollicite la base : la fréquence de la sonde côté ALB doit rester raisonnable (de l'ordre de 10 à 30 s).
- Une nouvelle dépendance indispensable s'ajoute par un nouvel adaptateur `HealthCheck`, sans modifier le contrôleur ; le nom qu'il expose fait partie du contrat d'exploitation.
