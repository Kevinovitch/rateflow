# 0015. Historique des conversions enregistré sur événement

## Statut

Accepté (RFL-15). Remplace partiellement [0003](0003-ports-et-doublures-en-memoire.md) (port de l'historique). Partiellement remplacé par [0016](0016-lecture-de-l-historique-des-conversions.md) (lecture de l'historique : port de lecture distinct, pas de lecture ajoutée à `ConversionHistory`).

## Contexte

Depuis RFL-14, chaque conversion réussie publie `ConversionPerformed` sur `event.bus`, sans écouteur ([ADR 0014](0014-bus-de-commandes-et-d-evenements.md)). RFL-15 doit enregistrer ces conversions dans PostgreSQL, sans que `ConvertCurrencyHandler` connaisse l'historique.

Le modèle préparé à RFL-5 ne convient pas : l'entité `Conversion` portait un `ExchangeRate` et recalculait le résultat ; or `ExchangeRate` refuse deux devises identiques, alors qu'une conversion EUR → EUR (taux `1`) est rendue à l'utilisateur et doit figurer dans son historique. Le port `ConversionRepository` prévoyait `save()` (remplacement) et `ofUser()`, une lecture qui relève de RFL-16.

Un écouteur du bus synchrone qui lève une exception fait échouer la requête : Messenger l'enveloppe dans `HandlerFailedException`, que `MessengerEventBus` déballe et relance (ADR 0014). Une base indisponible rendrait alors une erreur pour une conversion pourtant calculée.

## Décision

- **Entité `Conversion` à taux scalaire** : identifiant, `UserId`, montant source et converti (`Money`), taux en chaîne décimale exacte, date du taux, instant de la conversion. Pas d'`ExchangeRate` : la conversion est enregistrée telle qu'elle a été rendue, EUR → EUR compris. Le taux obéit aux règles de l'[ADR 0010](0010-precision-des-taux-de-change.md), vérifiées par l'entité : décimal, strictement positif, au plus `ExchangeRate::MAX_DECIMALS` (12) décimales, refusé au-delà (`InvalidExchangeRate`), jamais arrondi. L'entité vérifie aussi que le montant converti découle du taux : montant source × taux, produit exact en `BigDecimal`, arrondi une seule fois au demi pair (`HalfEven`) à la précision de la devise cible, comme `ExchangeRate::convert()` ; sinon `InconsistentConversion`. EUR → EUR au taux `1` satisfait cette règle. Aucun float.
- **Port `ConversionHistory`** (Domain), en ajout seul : `nextIdentity()` (le dépôt fournit l'identité, ADR 0003) et `record(Conversion)`. Aucune lecture : le test de contrat relit par un moyen propre à chaque adaptateur (méthode de la doublure en mémoire, `find()` de Doctrine après vidage du gestionnaire). La lecture paginée arrivera avec RFL-16, par son contrat.
- **Écouteur `App\Application\History\RecordConversionOnConversionPerformed`** (marqueur `EventHandler`, enregistré sur `event.bus` par `_instanceof`) : traduit l'événement en `Conversion` et appelle le port. `ConvertCurrencyHandler` n'est pas modifié ; Deptrac l'interdit de dépendre du port (couches `ConvertCurrency`, tout `App\Application\Conversion`, et `ConversionHistoryPort`).
- **Résilience** : si l'enregistrement échoue, la conversion répond quand même `200` avec son résultat. **L'exception est capturée dans l'écouteur** (`\Throwable`), journalisée au niveau `error` par le logger PSR-3, jamais relancée. Le journal porte l'identifiant de conversion, l'utilisateur (UUID, jamais l'adresse), les devises, la date du taux, l'instant et la classe de l'exception. Il ne porte ni montant ni message d'exception : PostgreSQL y joint la ligne refusée (`Failing row contains…`).
- **Une transaction pour l'historique seul** : la conversion n'écrit rien. `DoctrineConversionHistory` enregistre dans `wrapInTransaction()` ; après un échec, il réinitialise le gestionnaire d'entités que Doctrine a fermé, puis relance.
- **PostgreSQL, types exacts** : table `conversions`, montants `NUMERIC(19, 4)` (4 décimales, le maximum des devises ISO 4217 en circulation ; 15 chiffres avant la virgule, au-delà du plus grand montant converti possible, ADR 0014), taux `NUMERIC(24, 12)` (ADR 0010), devises `CHAR(3)`, date du taux `DATE`, instant `TIMESTAMP(0) WITH TIME ZONE`. Jamais de `float` ni de `double precision`. Relecture en chaînes (type `decimal` de DBAL) ; l'entité rend les montants à la précision de leur devise et le taux sans zéro non significatif. Index `(user_id, performed_at DESC)` pour RFL-16, `DESC` écrit à la main dans la migration (DBAL ne décrit pas le sens d'un index, sans écart pour `doctrine:schema:validate`).
- **Psr\Log dans l'Application** : couche Deptrac `Logger`, seul paquet vendor permis à l'Application. C'est une interface standard sans implémentation ; un port maison ne ferait que la recopier.

## Alternatives

- **Capturer dans `MessengerEventBus`** : tout événement deviendrait « au mieux », pour chaque écouteur présent et futur, et le bus n'aurait plus le contrat de l'ADR 0014 (exception relancée). Ne pas faire échouer la conversion est une règle de l'historique, pas du transport. L'écouteur la porte, se teste sans Messenger, et rien n'atteint Messenger : pas de `HandlerFailedException` à déballer, les autres écouteurs sont appelés.
- **Garder `ExchangeRate` dans l'entité** : EUR → EUR n'est pas représentable, sauf à relâcher l'invariant de deux devises distinctes pour tous les taux.
- **Faire échouer la conversion (500)** : l'utilisateur perd un résultat correct pour une écriture secondaire.
- **Transport asynchrone ou outbox** : garantirait l'enregistrement après une panne, au prix d'un worker et d'une table à exploiter. Sans besoin avéré, c'est écarté (YAGNI) ; un échec est visible dans les journaux.
- **Clé étrangère vers `users`** : l'entité référence l'utilisateur par son identifiant, sans association Doctrine. Une contrainte écrite à la main divergerait du mapping, et la suppression d'un compte n'est pas encore définie.
- **`NUMERIC` sans précision** : garde l'échelle saisie, mais ne borne rien. Les précisions choisies bornent les valeurs et documentent les limites.

## Conséquences

- Une conversion réussie crée une ligne ; une conversion refusée n'en crée aucune. Un enregistrement perdu n'est pas rejoué : il ne reste que le journal.
- Un écouteur ajouté plus tard choisit lui-même sa règle d'échec. Par défaut, son exception fait échouer la requête (ADR 0014).
- Une conversion incohérente avec son taux ne peut pas entrer dans l'historique ; si cela arrivait, l'écouteur le journaliserait comme tout échec, sans faire échouer la requête. La règle d'arrondi existe en deux endroits (`ExchangeRate::convert()` et `Conversion`) : la changer exige de modifier les deux, et un nouvel ADR (ADR 0010).
- L'instant est stocké à la seconde : deux conversions dans la même seconde n'ont pas d'ordre garanti dans l'historique.
- RFL-16 ajoutera la lecture au port, d'abord par son test de contrat, et s'appuiera sur l'index `(user_id, performed_at DESC)`.
