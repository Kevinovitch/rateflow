# 0012. Symfony Messenger et bus de queries synchrone

## Statut

Accepté (RFL-13).

## Contexte

Le document d'architecture prévoit un CQRS léger : les lectures (queries) et les écritures (commandes) sont des messages distincts, traités chacun par un handler de l'Application. Jusqu'ici, les points d'entrée appelaient directement les handlers (`MeController` → `GetUserProfileHandler`, `RegisterController` → `RegisterUserHandler`). RFL-13 ajoute une lecture exposée par API Platform (`GET /api/v1/currencies`) : c'est l'occasion de fixer comment une query passe de l'UI à l'Application, avant que les lectures et écritures se multiplient (conversion, historique).

L'Application ne dépend d'aucun vendor ([ADR 0001](0001-architecture-hexagonale-ddd-leger.md), `deptrac.yaml`) : elle ne peut porter ni attribut ni interface de Messenger.

## Décision

- **Symfony Messenger** (`symfony/messenger`) fournit le bus. Un seul bus pour l'instant, **`query.bus`** (`config/packages/messenger.yaml`), **synchrone** : aucun transport, la query est traitée dans la requête HTTP et son résultat rendu à l'appelant.
- **Toutes les queries passent par ce bus.** Une query est un objet de l'Application qui implémente l'interface de marquage `App\Application\Bus\Query<TResult>` (type du résultat, vérifié par PHPStan) ; son handler implémente `App\Application\Bus\QueryHandler` et reçoit la query dans `__invoke()`. `config/services.yaml` enregistre ces handlers sur `query.bus` (`_instanceof`) : l'Application reste sans attribut Symfony.
- **Port `QueryBus`** dans l'Application (`ask(Query): TResult`), implémenté par `App\Infrastructure\Bus\MessengerQueryBus`. Les points d'entrée (contrôleurs, State Providers d'API Platform) dépendent du port, pas de Messenger. L'adaptateur exige exactement un handler (`HandleTrait`) et relance telle quelle l'exception du handler, que Messenger enveloppe dans `HandlerFailedException` : la traduction en statut HTTP (`exception_to_status`) voit l'exception métier.
- **Un handler renvoie un modèle de lecture** de l'Application (par exemple `CurrencyView`, en chaînes), jamais un objet du Domain.
- Premier usage : `ListCurrencies` / `ListCurrenciesHandler`, envoyée par `CurrencyCollectionProvider` (RFL-13).
- **Hors de ce ticket** : `GetUserProfile` est encore appelée directement par `MeController` ; un ticket dédié l'alignera sur le bus. Le bus de commandes (`command.bus`) viendra avec RFL-14, la première écriture qui en a besoin.
- `GetUserProfile` est alignée sur le bus en RFL-47 : `MeController` l'envoie par `QueryBus` et n'appelle plus `GetUserProfileHandler` directement.

## Alternatives

- **Appel direct des handlers** (situation antérieure) : aucune dépendance, mais rien d'uniforme entre les points d'entrée, et aucun endroit commun pour des préoccupations transverses (journalisation, validation, transactions côté commandes) ; chaque contrôleur connaît la classe exacte du handler.
- **Bus asynchrone** (transport Doctrine, Redis ou AMQP) : une query doit répondre dans la requête, un transport n'apporterait que de la latence et un worker à exploiter. Rien d'asynchrone n'est prévu à ce stade ; un transport pourra être ajouté pour des commandes le jour où un besoin le justifie, par un nouvel ADR.
- **Bus maison** (interface et localisateur de handlers écrits à la main) : peu de code, mais à maintenir, sans middlewares ni outillage (`debug:messenger`).
- **Messenger utilisé directement dans l'UI** (`MessageBusInterface` + `HandleTrait` dans chaque provider) : chaque point d'entrée devrait déballer `HandlerFailedException` et typer le résultat lui-même.

## Conséquences

- Une nouvelle lecture = une query, un handler `QueryHandler`, un appel à `QueryBus::ask()` ; `bin/console debug:messenger` liste les queries et leur handler.
- Une query sans handler, ou avec plusieurs, échoue à l'exécution (`LogicException`) : chaque query a un test qui passe par le bus réel (test fonctionnel ou `MessengerQueryBusTest`).
- Les handlers restent des classes PHP simples, testées unitairement sans bus.
- Les messages de Symfony gérés par défaut (`RunCommandMessage`, `RunProcessMessage`) apparaissent aussi sur `query.bus` ; rien ne les y envoie.
