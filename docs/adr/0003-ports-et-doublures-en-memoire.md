# 0003. Ports du domaine et doublures en mémoire

## Statut

Accepté (RFL-5, appliqué à RFL-7). Remplace partiellement [0001](0001-architecture-hexagonale-ddd-leger.md) (emplacement des ports). Partiellement remplacé par [0015](0015-historique-des-conversions-sur-evenement.md) (port de l'historique : `ConversionHistory` remplace `ConversionRepository`).

## Contexte

Les cas d'usage de RateFlow ont besoin de taux de change (fournis à terme par Frankfurter), d'enregistrer des utilisateurs et de conserver l'historique de leurs conversions (à terme avec Doctrine). Ces besoins doivent être exprimés avant leurs implémentations techniques, et les cas d'usage doivent pouvoir être testés sans base de données ni réseau.

L'[ADR 0001](0001-architecture-hexagonale-ddd-leger.md) place les ports dans l'Application. Or `UserRepository`, `ConversionRepository` et `ExchangeRateProvider` ne décrivent pas une technique mais des notions métier (« les utilisateurs connus », « l'historique des conversions », « la source des taux »), formulées uniquement avec des types du Domain.

## Décision

- **Les ports métier sont des interfaces du Domain**, à côté de leur modèle : `src/Domain/User/UserRepository`, `src/Domain/Conversion/ConversionRepository`, `src/Domain/Money/ExchangeRateProvider`. C'est l'inversion des dépendances : le Domain fixe le contrat, l'Infrastructure l'implémente et dépend du Domain, jamais l'inverse. Cet ADR remplace sur ce point l'ADR 0001 : l'Application ne portera que les ports propres à l'orchestration des cas d'usage, sans équivalent métier.
- **Aucune notion technique** dans leurs signatures ni leurs docblocks (ni SQL, ni HTTP, ni cache). Les échecs s'expriment en exceptions métier : `ExchangeRateUnavailable` couvre tout taux indisponible, quelle qu'en soit la cause, qu'un adaptateur peut joindre comme exception précédente.
- **Le dépôt fournit l'identité** (`nextIdentity()`), en UUID : l'entité a un identifiant avant d'être enregistrée.
- **Doublures en mémoire** dans `tests/Double` (`App\Tests\Double`) : `InMemoryUserRepository`, `InMemoryConversionRepository`, `InMemoryExchangeRateProvider`. Elles sont du code de test, jamais chargées par l'application, et ne figurent pas dans `src/`.
- **Tests de contrat** dans `tests/Contract` : une classe abstraite par port (`UserRepositoryContractTest`, `ConversionRepositoryContractTest`, `ExchangeRateProviderContractTest`) décrit le comportement attendu ; chaque adaptateur l'étend en ne fournissant que sa fabrique. Les doublures l'exécutent dans la suite `unit`.

## Alternatives

- **Ports dans l'Application**, conformément à la lettre de l'ADR 0001 : les entités et leurs dépôts seraient séparés, et le Domain ne pourrait pas nommer ses propres besoins.
- **Mocks PHPUnit** (`createMock`, `expects()`) : ils vérifient des appels (implémentation) plutôt qu'un état (comportement), se réécrivent dans chaque test et cassent au moindre réagencement ; rien ne garantit qu'ils se comportent comme le vrai adaptateur. Une doublure en mémoire est écrite une fois, réutilisée partout et soumise au même contrat que l'adaptateur réel.
- **Tester les cas d'usage contre Doctrine et Frankfurter** : lent, dépendant de l'environnement et du réseau.

## Conséquences

- Les cas d'usage se testent en tests unitaires purs, avec les doublures en mémoire.
- Les futurs adaptateurs Doctrine et Frankfurter étendront les tests de contrat (en suite `integration`) : une doublure et un adaptateur réel qui passent le même contrat sont interchangeables, ce qui légitime les tests écrits avec la doublure. Un comportement ajouté à un port passe d'abord par son contrat.
- Les contrats fixent des choix observables : recherche par e-mail normalisé, enregistrement d'un même identifiant valant mise à jour, historique de la plus récente à la plus ancienne conversion, aucun taux déduit (ni inverse, ni croisé, ni pour deux devises identiques).
- Deptrac n'a pas changé : `tests/Double` et `tests/Contract` relèvent de la couche `Tests` (`tests/.*`) et le Domain ne dépend toujours que de Brick.
