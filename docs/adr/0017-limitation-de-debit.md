# 0017. Limitation de débit : compteurs Redis, conversions par utilisateur, échecs de connexion

## Statut

Accepté (RFL-19). Partiellement remplacé par [0019](0019-journaux-json-et-correlation.md) (IP du client derrière l'équilibreur : proxies de confiance).

## Contexte

L'API publique doit borner deux usages : les conversions, qui coûtent une écriture en base et parfois un appel à Frankfurter (60 requêtes par minute et par utilisateur au plus), et les tentatives de connexion, cible du test de mots de passe en série (5 échecs par minute). En production, l'application tourne sur plusieurs tâches ECS derrière un équilibreur ([ADR 0006](0006-infrastructure-terraform.md)) : une requête peut arriver sur n'importe laquelle. Les refus doivent suivre le format d'erreur de l'API (Problem Details, RFC 7807 / 9457) et dire au client quand réessayer.

## Décision

- **Composant `symfony/rate-limiter`**, limites en paramètres (`config/packages/rate_limiter.yaml`).
- **Compteurs dans Redis**, pool dédié `cache.rate_limiter` (`config/packages/cache.yaml`), sur la connexion Redis existante à délais courts (`app.exchange_rates.redis`, 0,5 s : [ADR 0011](0011-cache-des-taux-et-repli.md)). **Jamais en mémoire ni sur disque** : chaque tâche ECS aurait son propre compteur, et un client réparti sur N tâches obtiendrait N fois la limite ; un redémarrage ou un déploiement les remettrait à zéro. Redis est le seul état déjà partagé par toutes les tâches, et chaque entrée y expire d'elle-même (TTL posé par le limiteur). Le pool vide ses entrées avec `cache:pool:clear cache.rate_limiter`.
- **Conversions** : limiteur `conversions`, **fenêtre glissante** de 60 requêtes par minute, **par utilisateur authentifié** (clé : empreinte SHA-256 de son identifiant, pour ne pas écrire d'adresse e-mail en clair dans Redis), jamais par IP : plusieurs utilisateurs derrière une même IP ne se gênent pas, et un utilisateur ne contourne pas sa limite en changeant d'IP. Appliqué uniquement à `POST /api/v1/conversions`.
- **Vérification dans l'UI**, écouteur `App\UI\Api\ConversionRateLimitListener` sur `kernel.request`, après le firewall : la limitation est une préoccupation HTTP, propre à cet adaptateur d'entrée. `ConvertCurrencyHandler` et le domaine ne changent pas, et un autre adaptateur (commande, file de messages) n'en hériterait pas à tort. La requête refusée s'arrête avant le contrôleur : ni validation du corps, ni commande, ni handler, ni événement `ConversionPerformed`, donc rien dans l'historique. Toute requête comptée consomme un jeton, même refusée ensuite pour données invalides (`422`).
- **Connexion** : `login_throttling` natif du firewall `api` (Symfony Security) : 5 tentatives par minute, fenêtre fixe, clé **adresse + IP**, plus une limite de 25 par IP seule (5 × `max_attempts`, valeur de Symfony). Une connexion réussie remet les compteurs à zéro ; la 6e tentative est refusée **avant** la vérification du mot de passe, même s'il est juste. Même pool Redis.
- **Réponse `429`** en `application/problem+json`, au format de RFL-18, avec **`Retry-After`** en secondes. Conversions : `TooManyRequestsHttpException` rendue par `ProblemDetailsExceptionListener`. Connexion : Lexik répondrait `401 Invalid credentials` à l'exception `TooManyLoginAttemptsAuthenticationException` ; `AuthenticationProblemDetailsListener` la remplace par une `429`. Le composant ne transmet le délai de connexion qu'en minutes arrondies au-dessus : `Retry-After` vaut ce nombre × 60, jamais moins que l'attente réelle.
- **En-têtes `RateLimit-Limit`, `RateLimit-Remaining`, `RateLimit-Reset`** sur toutes les réponses de `POST /api/v1/conversions`, `429` comprise (noms du brouillon IETF « RateLimit header fields for HTTP »). `RateLimit-Reset` : secondes avant qu'une requête soit de nouveau acceptée, `0` tant qu'il en reste ; sur une `429`, il égale `Retry-After`. Pas d'en-têtes `RateLimit-*` sur la connexion : les annoncer aiderait un attaquant à calibrer ses essais.
- **Tests** : l'environnement `test` relève les limites (les compteurs vivent une minute dans Redis, d'un test et d'un lancement de suite à l'autre) ; les tests de la limitation démarrent `App\Tests\ProductionRateLimitsKernel`, qui rétablit les valeurs déclarées hors `when@test`.

## Alternatives

- **Stockage en mémoire ou sur disque (`cache.app`)** : compteur par tâche, perdu au redéploiement ; voir ci-dessus.
- **Limiter dans `ConvertCurrencyHandler`** ou dans un middleware du bus de commandes : la limite deviendrait une règle de l'Application, appliquée à tout appelant, et le handler dépendrait d'une notion HTTP.
- **Clé par IP pour les conversions** : pénalise les utilisateurs derrière un NAT d'entreprise et se contourne en changeant d'IP ; l'utilisateur est connu, puisque la route exige un token.
- **Fenêtre fixe pour les conversions** : autorise jusqu'à deux fois la limite à cheval sur deux fenêtres ; la fenêtre glissante lisse. Le `token_bucket` autoriserait des rafales au-delà de ce que le ticket décrit.
- **Limiteur maison pour la connexion** : `login_throttling` compte déjà les échecs, remet à zéro sur succès et refuse avant de vérifier le mot de passe.
- **`symfony/lock` autour des compteurs** : supprimerait la course entre deux requêtes simultanées du même utilisateur (lecture puis écriture du compteur), au prix d'un aller-retour Redis de plus par requête. Écarté pour l'instant (voir Conséquences).

## Conséquences

- **Panne de Redis : la limitation s'ouvre** (fail open). Comme pour les taux (ADR 0011), le pool intercepte l'erreur, la journalise et répond comme un cache vide : les requêtes passent sans limite, au plus 1 s plus lentes (délais de 0,5 s en lecture et en écriture), plutôt que de rendre l'API indisponible avec son cache.
- **Sans verrou**, deux requêtes simultanées d'un même utilisateur peuvent lire le même compteur : la limite peut être dépassée de quelques requêtes en rafale parallèle, jamais durablement.
- **IP du client** : la clé de connexion et la limite par IP reposent sur `Request::getClientIp()`. Derrière l'équilibreur, elle ne vaut l'IP du client que si les proxies de confiance sont déclarés (`SYMFONY_TRUSTED_PROXIES` / `framework.trusted_proxies`) ; sinon tous les clients partagent l'IP de l'équilibreur, et 25 échecs par minute, toutes adresses confondues, bloqueraient la connexion de tous. À régler avec la configuration de production, hors de ce ticket.
- Changer une limite ne demande qu'un paramètre ; changer de stockage, de politique ou de clé exige un nouvel ADR.
