# 0020. Deux firewalls, session pour le front et JWT pour l'API, cas d'usage partagés

## Statut

Accepté (RFL-26).

## Contexte

Le front Twig (RFL-25, `src/UI/Web`) doit permettre de s'inscrire, de se connecter et de se déconnecter. L'API authentifie déjà par JWT sans état et refresh token ([ADR 0009](0009-jwt-sans-etat-refresh-token.md)), avec limitation des échecs de connexion dans Redis ([ADR 0017](0017-limitation-de-debit.md)). Un navigateur sans JavaScript applicatif ne peut pas garder un JWT hors de portée d'un script injecté ni le joindre à chaque navigation ; le cookie de session est le mécanisme natif. Un même compte doit servir aux deux. `deptrac.yaml` limite le front à l'Application (couche `UIWeb`), sans Domain ni Infrastructure. Avant ce ticket, `POST /api/v1/register` appelait `RegisterUserHandler` directement, hors du bus de commandes ([ADR 0014](0014-bus-de-commandes-et-d-evenements.md), Alternatives).

## Décision

- **Deux firewalls** (`config/packages/security.yaml`) : `api` (`^/api/v1`) **inchangé**, sans état, JWT ; `main` (tout le reste) **en session**, paresseux, avec `form_login` sur `/connexion` (point d'entrée : une page protégée redirige vers `/connexion`), `logout` sur `/deconnexion` et `login_throttling`. **Même provider** `app_users` (`SecurityUserProvider`) : un compte créé d'un côté se connecte de l'autre ; `refreshUser()` recharge l'utilisateur à chaque requête du front, un compte supprimé perd sa session.
- **CSRF partout où le cookie de session agit** : formulaire d'inscription (Symfony Form, jeton `submit`), connexion (`enable_csrf`, jeton `authenticate`), déconnexion (`enable_csrf`, jeton `logout`, **POST seulement** : un lien ou une image ne déconnecte pas). Jetons **stockés en session** (`config/packages/csrf.yaml`) : les jetons sans état de la recette Symfony exigent le contrôleur Stimulus `csrf_protection` ou des en-têtes `Origin`/`Referer`, que le front n'utilise pas. L'API, sans cookie, n'en a pas besoin.
- **Limitation des échecs** : `login_throttling` du firewall `main`, mêmes paramètres et même pool Redis `cache.rate_limiter` que l'`api` ; compteurs propres à chaque firewall.
- **Cas d'usage partagé** : `RegisterUser` devient une `Command<UserId>` et `RegisterUserHandler` un `CommandHandler`. L'API et le front envoient **la même commande sur le `CommandBus`** ; aucune règle métier dans les contrôleurs. Le handler traduit les refus du Domain (`InvalidEmail`, `EmailAlreadyUsed`, y compris celui levé par la contrainte d'unicité en cas d'inscriptions simultanées) en une exception de l'Application, `RegistrationRefused`, dont le motif (`RegistrationRefusal`) est lu par chaque adaptateur : 422 Problem Details inchangée pour l'API, message en français sur le champ pour le front.
- **Contraintes de saisie par adaptateur** : `RegistrationData` (front) reprend celles de `RegisterRequest` (API) : non vide, format e-mail, longueur, `PasswordStrength`. Deptrac interdit au front de dépendre de l'API, et l'Application ne porte aucun attribut Symfony.
- **Connexion automatique après inscription** par `Security::login()` avec l'authentificateur `form_login` du firewall `main`, puis message flash « Compte créé » et redirection vers `/conversion`. La couche `UIWeb` peut donc dépendre de `Security` (Symfony Security : `Security`, `AuthenticationUtils`, `UserProviderInterface`), toujours sans Domain ni Infrastructure.
- **Français** : `symfony/translation` traduit les messages des composants (validateur, formulaires, sécurité : « Identifiants invalides. », « Jeton CSRF invalide. ») ; les routes du front ont la locale `fr`, l'API garde l'anglais (locale par défaut `en`), ses messages ne changent pas.
- **`/conversion`** : page protégée (`ROLE_USER`, `access_control`) avec seulement un titre ; RFL-27 y ajoutera le formulaire.

## Alternatives

- **Un seul firewall JWT pour tout**, token en cookie : réinvente la session, il faudrait quand même du CSRF, et le refresh token serait à gérer côté navigateur.
- **Firewalls séparés avec providers distincts** : deux chargements du même utilisateur, à maintenir en parallèle, sans bénéfice.
- **Front qui appelle l'API en HTTP** : un aller-retour réseau pour rien, la session devrait porter un JWT.
- **Laisser le front attraper les exceptions du Domain** : contraire à la couche `UIWeb` (Application uniquement) ; chaque adaptateur dépendrait des exceptions internes du Domain.
- **Valider le mot de passe dans le handler** derrière un port (politique de mot de passe) : supprimerait la double déclaration des contraintes, mais changerait le contrat d'erreur de l'API (codes de violation) ; hors du périmètre de RFL-26.
- **Jetons CSRF sans état** (recette Symfony 7.2+) : voir ci-dessus, demandent du JavaScript ou des en-têtes que tous les navigateurs n'envoient pas.
- **Déconnexion par lien GET** : déclenchable par un site tiers (image, lien), même avec un jeton dans l'URL qui finirait dans les journaux.

## Conséquences

- `bin/console debug:firewall main` montre `FormLoginAuthenticator`, point d'entrée de `main` ; `api` ne change pas, ses tests restent verts.
- Toute nouvelle page du front réservée aux utilisateurs connectés s'ajoute à `access_control` (ou exige le rôle dans son contrôleur).
- Les contraintes de saisie de l'inscription sont déclarées deux fois (`RegisterRequest`, `RegistrationData`) : toute évolution de la politique de mot de passe touche les deux, ou passe par l'alternative du port.
- Le jeton de session contient l'utilisateur sérialisé (`SecurityUser` et son `User`) ; rechargé à chaque requête par le provider.
