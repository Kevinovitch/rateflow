# 0016. Lecture de l'historique des conversions : DBAL, pagination, jours de Paris

## Statut

Accepté (RFL-16). Remplace partiellement [0015](0015-historique-des-conversions-sur-evenement.md) (lecture de l'historique).

## Contexte

RFL-15 enregistre chaque conversion dans la table `conversions` par le port d'écriture `ConversionHistory` (Domain, ajout seul) et l'ORM. L'[ADR 0015](0015-historique-des-conversions-sur-evenement.md) prévoyait d'ajouter la lecture à ce port. RFL-16 expose `GET /api/v1/conversions` : l'historique de l'utilisateur authentifié, paginé, filtrable par devise source, devise cible et période.

Lire par l'ORM reconstituerait une entité `Conversion` par ligne (identifiant, `Money`, revérification du taux et de la cohérence du montant) pour la défaire aussitôt en chaînes : un coût sans intérêt pour un affichage. Les filtres de dates posent une autre question : un « jour » n'a de sens que dans un fuseau, alors que les instants sont stockés en `TIMESTAMP WITH TIME ZONE`.

## Décision

- **Côté lecture séparé (CQRS)** : port `App\Application\History\ConversionHistoryReader`, distinct de `ConversionHistory`, qui ne change pas. Il rend des **modèles de lecture** de l'Application (`ConversionView`, tout en chaînes) et le **total** des conversions retenues, sans entité. Il est dans l'Application, pas dans le Domain : il ne décrit pas une notion métier mais une projection pour l'affichage, comme les vues rendues par les handlers de queries ([ADR 0012](0012-messenger-bus-de-queries.md)). C'est un port propre à l'orchestration au sens de l'[ADR 0003](0003-ports-et-doublures-en-memoire.md).
- **Adaptateur `DbalConversionHistoryReader`** : SQL paramétré sur la connexion Doctrine DBAL, sans l'ORM. Conditions fixes, valeurs toujours en paramètres. Le filtre commence par `user_id` et le tri par `performed_at DESC` : l'index `(user_id, performed_at DESC)` posé par RFL-15 sert la page et le comptage (vérifié sur PostgreSQL par le test d'intégration). **Ordre total** : `performed_at DESC, id DESC`, car l'instant est stocké à la seconde (ADR 0015) ; sans `id`, deux conversions de la même seconde pourraient changer de page d'une lecture à l'autre.
- **Aucun float** : PostgreSQL rend montants et taux en texte (`::text`). Les montants, stockés à 4 décimales, sont ramenés à la précision de leur devise par `Money` (qui refuse toute décimale significative perdue, donc toute donnée incohérente) ; le taux perd ses zéros non significatifs par `trim_scale()`, comme `Conversion::rate()`. L'instant est rendu en ISO 8601 UTC, quel que soit le fuseau de la session.
- **L'utilisateur vient du token**, jamais d'un paramètre : la query `ListConversions` porte son adresse, résolue en `UserId` par `UserIdResolver`, la résolution de RFL-14 sortie de `ConvertCurrencyHandler` pour être partagée.
- **Pagination** : `page` (1 par défaut) et `itemsPerPage` (30 par défaut, **100 au plus**), constantes de `ListConversionsHandler` reprises par la ressource API Platform. Au-delà de 100, refus (`422`) plutôt que réduction silencieuse : le client sait que sa demande n'est pas servie telle quelle. Une page au-delà de la dernière est vide, sans erreur. Réponse Hydra : `totalItems` et vue `first` / `previous` / `next` / `last` (`TraversablePaginator` rendu par le provider). La pagination reste déclarée sur l'opération pour que l'OpenAPI décrive la vue, mais le service de pagination d'API Platform n'est jamais appelé ; `page` et `itemsPerPage` sont documentés sur l'opération avec leurs vraies bornes ; membres sans `@id`, aucune opération ne servant une conversion seule (comme les devises, RFL-13).
- **Validation dans le handler**, comme RFL-14 : `page` entier ≥ 1, `itemsPerPage` entier de 1 à 100, `from` et `to` dates `YYYY-MM-DD` existantes, `from` au plus tard `to`. Toutes les erreurs sont rendues ensemble, une violation par paramètre (`422` Problem Details d'API Platform, via `ValidationException`). Les paramètres d'API Platform ne portent que la documentation (`constraints: []`). `source` et `target` ne sont pas validés : comparés à l'identique, une devise inconnue ou absente du catalogue ne retient rien (liste vide), sans appel au catalogue.
- **Jours de Paris** : `from` et `to` sont **inclus** et désignent des jours du fuseau `Europe/Paris` (paramètre `app.conversion_history.timezone`, `config/services.yaml`), heure d'été comprise. Le handler les convertit en instants : `[from 00:00 ; lendemain de to 00:00[` dans ce fuseau, borne de fin exclue. Un jour de changement d'heure dure donc 23 h ou 25 h.

## Alternatives

- **Lecture ajoutée au port `ConversionHistory`** (prévu par l'ADR 0015) : le port d'écriture du Domain rendrait des vues d'affichage, ou l'adaptateur reconstituerait des entités pour rien. Lecture et écriture n'évoluent pas pour les mêmes raisons (nouveaux filtres d'un côté, règles d'enregistrement de l'autre).
- **ORM et DQL** : hydratation d'entités, ou résultats scalaires DQL sans gain sur le SQL, pour une requête simple dont on veut maîtriser l'usage de l'index.
- **Pagination native d'API Platform** (`Pagination` et ses erreurs) : `page=0` y donne `400` et un `itemsPerPage` trop grand y est réduit en silence, alors que le ticket demande `422` avec une violation par champ ; ses règles seraient aussi hors de l'Application.
- **Pagination par curseur** (`performed_at`, `id`) : stable même si des conversions arrivent entre deux pages, mais sans `totalItems` ni `last`, demandés par le ticket. À reconsidérer si l'historique d'un utilisateur devient très long (le coût d'`OFFSET` croît avec la page).
- **Jours UTC** : plus simple, mais une conversion faite le 16/11 à 00:30 à Paris (le 15 à 23:30 UTC) serait comptée le 15 : les utilisateurs, en France, ne retrouveraient pas leurs journées. Un fuseau par utilisateur (profil ou en-tête) n'est pas demandé ; le paramètre en tient lieu.
- **Doublure en mémoire soumise à un contrat** (ADR 0003) : elle réécrirait filtrage, tri et comptage, la logique même de l'adaptateur. Le handler est testé avec une doublure espion ; le lecteur l'est sur PostgreSQL.

## Conséquences

- Deux requêtes (page, puis total), hors transaction : une conversion enregistrée entre les deux peut décaler le total d'une unité, sans conséquence pour une liste.
- Une conversion enregistrée pendant qu'un client parcourt les pages décale les suivantes d'un élément (pagination par décalage) ; l'ordre total garantit seulement qu'à données égales, deux lectures donnent les mêmes pages.
- Changer le fuseau des filtres ne demande qu'un paramètre ; un fuseau inconnu fait échouer le conteneur dès la construction du handler.
- `ConvertCurrencyHandler` dépend désormais de `UserIdResolver` au lieu de `UserRepository` ; son comportement ne change pas.
- Une ligne incohérente (montant plus précis que sa devise) fait échouer la lecture (`500`) plutôt que d'être arrondie : elle ne peut venir que d'une écriture hors de l'entité `Conversion`.
