# 0009. Authentification JWT sans état et refresh token à usage unique

## Statut

Accepté (RFL-9), complété par la déconnexion (RFL-10).

## Contexte

L'API REST (`/api/v1`) doit authentifier les utilisateurs inscrits (RFL-8) pour protéger ses routes. Elle est consommée par des clients HTTP (front, scripts), tourne sur plusieurs tâches ECS Fargate derrière un ALB ([ADR 0006](0006-infrastructure-terraform.md)) et répond déjà avec `stateless: true` côté API Platform. L'[ADR 0001](0001-architecture-hexagonale-ddd-leger.md) impose un Domain et une Application indépendants du framework.

## Décision

- **Access token JWT sans état** (lexik/jwt-authentication-bundle), envoyé dans `Authorization: Bearer`. Le serveur le vérifie avec la clé publique, sans session ni lecture de token en base ; seul l'utilisateur est rechargé (claim `username`, l'adresse e-mail) pour qu'un compte supprimé perde l'accès.
- **RS256** (paire de clés RSA) plutôt que HS256 : seule l'application qui émet les tokens détient la clé privée ; un autre service pourra vérifier les tokens avec la clé publique sans pouvoir en signer. Clés et passphrase sont fournies par `JWT_SECRET_KEY`, `JWT_PUBLIC_KEY` et `JWT_PASSPHRASE`, jamais commitées (`make jwt-keys` en local, générées à la volée en CI).
- **TTL de l'access token : 900 s.** Un JWT ne se révoque pas avant son expiration : une durée courte borne l'usage d'un token volé.
- **Refresh token** (gesdinet/jwt-refresh-token-bundle) : chaîne opaque stockée en base (table `refresh_tokens`, entité `App\Infrastructure\Security\RefreshToken`, mapping XML comme l'[ADR 0008](0008-doctrine-orm-mapping-xml.md)), valable **30 jours**, échangée sur `POST /api/v1/token/refresh`.
- **Stockage haché** (`hash_tokens`) : la table ne contient que l'empreinte SHA-256 du token (`sha256$…`, 71 caractères, dans la colonne `refresh_token` existante). Une copie de la base (sauvegarde, injection SQL en lecture) ne permet donc pas de rafraîchir, et l'empreinte présentée comme token est refusée. SHA-256 sans sel suffit : le token est aléatoire et long, il n'y a rien à deviner par dictionnaire, contrairement à un mot de passe. `accept_stored_in_the_clear` est désactivé, aucun token n'ayant jamais été stocké en clair.
- **Usage unique avec rotation** (`single_use: true`) : chaque refresh supprime le token présenté et en renvoie un nouveau (lui-même valable 30 jours). Un token réutilisé, volé ou rejoué, est refusé. Supprimer les lignes d'un utilisateur révoque ses sessions.
- **Adaptateurs en infrastructure** : `SecurityUser` enveloppe le `User` du Domain (`UserInterface`, `PasswordAuthenticatedUserInterface`) et `SecurityUserProvider` s'appuie sur le port `UserRepository::ofEmail`. Une couche Deptrac `Security` (Symfony Security, Lexik, Gesdinet) est interdite au Domain et à l'Application.
- **Routes publiques** : sous `/api/v1`, seules `register`, `login`, `token/refresh` et la documentation se passent de token. La documentation comprend `docs`, puis, en lecture seule (`GET`, `HEAD`), le point d'entrée d'API Platform (`/api/v1`, `/api/v1/index.{format}`), les contextes JSON-LD (`contexts/`), les identifiants de nœuds anonymes (`.well-known/genid/`) et les descriptions d'erreurs de validation (`validation_errors/`). Aucune n'expose de donnée utilisateur ; toute autre route exige un access token.
- **Déconnexion** (RFL-10) : `POST /api/v1/logout`, logout natif du firewall `api`. L'écouteur de Gesdinet (`invalidate_token_on_logout`) supprime le refresh token reçu dans le corps (`refresh_token`), retrouvé par son empreinte comme au refresh. Seul ce token est invalidé : les autres sessions de l'utilisateur restent ouvertes, et un token appartenant à un autre utilisateur n'est pas touché. La route exige un access token valide : Symfony traite le logout avant `access_control`, `App\UI\Api\LogoutListener` vérifie donc `IS_AUTHENTICATED_FULLY` lui-même et refuse par la même `401` que les autres routes. Il remplace aussi la réponse de Gesdinet : `204` que le token ait été supprimé, soit inconnu ou déjà invalidé (idempotent, ne révèle pas son existence), `400` Problem Details si `refresh_token` manque.
- **Erreurs** : toutes les `401` sont rendues en Problem Details (`App\UI\Api\AuthenticationProblemDetailsListener`), avec un détail fixe par cas ; des identifiants refusés donnent le même message que l'adresse existe ou non.

## Alternatives

- **Sessions et cookie** : révocation immédiate, mais un état partagé entre tâches (Redis), une protection CSRF et un modèle peu adapté aux clients non navigateur.
- **JWT seul, longue durée** : simple, mais un token volé reste valable jusqu'à son expiration, sans moyen de le révoquer.
- **HS256** : une seule clé secrète partagée, qui permet aussi de signer ; à exclure dès qu'un autre service doit vérifier les tokens.
- **Refresh token stocké en clair** : comportement par défaut de Gesdinet, mais quiconque lit la table peut ouvrir la session de chaque utilisateur pendant 30 jours.
- **Refresh token réutilisable** : pas d'écriture à chaque refresh, mais un token volé reste utilisable 30 jours en parallèle de l'utilisateur légitime.
- **Liste de révocation des JWT** : redonne un état à chaque requête, ce que le TTL court rend inutile. Écartée aussi pour la déconnexion (YAGNI) : elle seule permettrait de révoquer l'access token en cours.
- **Déconnexion sans access token** (refresh token seul, comme l'accepte Gesdinet) : permettrait de se déconnecter après expiration de l'access token, mais laisserait la route hors de la règle commune ; le client peut d'abord rafraîchir, ou simplement oublier ses tokens.

## Conséquences

- Limite assumée : une déconnexion ne révoque pas l'access token en cours, qui reste valable jusqu'à son expiration (15 minutes au plus). Le client doit l'oublier ; une liste noire ne sera ajoutée que si un besoin le justifie.
- La rotation fait expirer les refresh tokens de façon glissante : un client actif au moins une fois tous les 30 jours reste connecté.
- Chaque environnement doit fournir sa paire de clés et sa passphrase ; l'image de production et l'infrastructure les recevront dans un ticket dédié. Changer de clés invalide tous les access tokens émis, pas les refresh tokens.
- Les refresh tokens expirés s'accumulent en base : `bin/console gesdinet:jwt:clear` les purge (tâche planifiée à prévoir).
- Si un client envoie deux refresh simultanés avec le même refresh token, le second échoue (`401`) et le client doit se reconnecter.
