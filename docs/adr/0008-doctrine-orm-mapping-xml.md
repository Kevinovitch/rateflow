# 0008. Doctrine ORM avec mapping XML hors du domaine

## Statut

Accepté (RFL-8).

## Contexte

Jusqu'à RFL-20, seul Doctrine DBAL était installé (connexion et sonde `/health`). L'inscription (RFL-8) est le premier besoin de persistance : enregistrer des `User`, entités du Domain composées de value objects (`UserId`, `Email`, `HashedPassword`). L'[ADR 0001](0001-architecture-hexagonale-ddd-leger.md) impose que le mapping se fasse hors des classes du domaine, et Deptrac interdit au Domain toute dépendance vendor.

## Décision

- **Doctrine ORM 3** est installé ; le dépôt `App\Infrastructure\Persistence\Doctrine\DoctrineUserRepository` implémente le port `App\Domain\User\UserRepository`.
- **Mapping XML** dans `src/Infrastructure/Persistence/Doctrine/Mapping` (`User.orm.xml`), validé contre le XSD (`validate_xml_mapping`) : aucun attribut ORM dans `src/Domain`.
- **Un type DBAL par value object** (`user_id`, `email`, `hashed_password`, dans `src/Infrastructure/Persistence/Doctrine/Type`) : l'entité est hydratée avec ses value objects, sans champ technique ni conversion dans le Domain. `user_id` est un UUID natif PostgreSQL ; l'adresse est stockée normalisée, si bien qu'un index unique simple (`users_email_unique`) garantit l'unicité sans tenir compte de la casse.
- **Concessions du Domain à l'ORM**, limitées à deux et sans import vendor :
  - les entités ne sont pas `final` (Doctrine génère un proxy qui en hérite ; PHP 8.3 ne permet pas les objets paresseux natifs) : `@final` dans le docblock signale l'intention ;
  - les identifiants utilisés comme clé primaire sont `Stringable` (Doctrine indexe ses entités par leur représentation textuelle).
- **Traduction des erreurs** : une violation de `users_email_unique` devient `EmailAlreadyUsed` ; c'est la garantie d'unicité en cas d'inscriptions simultanées, la vérification préalable du cas d'usage n'étant qu'une optimisation. Le gestionnaire d'entités, fermé par Doctrine après l'échec, est alors réinitialisé via le `ManagerRegistry`.
- **Remplacement d'un utilisateur** (contrat de `save()`, [ADR 0003](0003-ports-et-doublures-en-memoire.md)) : l'entité étant immuable, c'est une suppression suivie d'une insertion, dans une transaction.

## Alternatives

- **Attributs ORM dans le Domain** : le plus courant avec Symfony, mais contraire à l'ADR 0001 et à Deptrac.
- **DBAL seul** (SQL écrit à la main dans le dépôt) : pas de proxy ni d'entité non `final`, mais tout le mapping et l'hydratation à maintenir à la main pour chaque entité.
- **Mapping PHP** (`ClassMetadataBuilder` dans l'Infrastructure) : vérifié par PHPStan, mais plus verbeux et moins répandu que XML, seul format déclaratif hors des classes que Doctrine valide par schéma.
- **Embeddables** au lieu de types DBAL : colonnes préfixées et value objects reconstruits par réflexion, sans validation à la lecture.

## Conséquences

- Les migrations peuvent être générées (`doctrine:migrations:diff`) puis relues ; la CI applique les migrations avant les tests d'intégration et fonctionnels.
- Chaque nouvelle entité ajoute un fichier `.orm.xml`, ses types éventuels dans `config/packages/doctrine.yaml` et un adaptateur qui étend le test de contrat de son port (suite `integration`).
- `Doctrine\ORM\OptimisticLockException` retrouve son statut 409 dans `exception_to_status` d'API Platform.
