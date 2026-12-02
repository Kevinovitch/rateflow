# 0018. Clés JWT de production dans Secrets Manager, hors de l'état Terraform

## Statut

Accepté (RFL-44).

## Contexte

L'access token est signé en RS256 ([ADR 0009](0009-jwt-sans-etat-refresh-token.md)) : l'application a besoin d'une clé privée chiffrée, de sa passphrase et de la clé publique, fournies par `JWT_SECRET_KEY`, `JWT_PASSPHRASE` et `JWT_PUBLIC_KEY`. En local et en CI, ce sont des chemins vers `config/jwt/`, générés à la volée et jamais commités. En production, rien ne les fournissait : `POST /api/v1/login` ne pouvait pas fonctionner.

Les autres secrets de prod (`DATABASE_URL`, `REDIS_URL`, `APP_SECRET`) sont générés par Terraform et injectés par la définition de tâche ECS ([ADR 0006](0006-infrastructure-terraform.md)) : leurs valeurs figurent dans l'état, chiffré dans S3. Pour la clé de signature, cette exposition n'est pas souhaitable : quiconque lit l'état (ou une de ses versions, le bucket étant versionné) pourrait émettre des tokens valides pour n'importe quel utilisateur, pendant toute la durée de vie de la clé.

## Décision

- **Secrets créés par Terraform, valeurs déposées hors Terraform.** `infra/prod/secrets.tf` déclare trois `aws_secretsmanager_secret` (`rateflow/prod/JWT_SECRET_KEY`, `JWT_PUBLIC_KEY`, `JWT_PASSPHRASE`), sans `aws_secretsmanager_secret_version`. Les valeurs ne passent ni par le code, ni par Terraform, ni par son état ; un test Terraform (`tests/jwt_secrets.tftest.hcl`) échoue si l'une d'elles est ajoutée aux secrets versionnés.
- **Génération par `infra/scripts/jwt-keys.sh`**, lancé après l'apply et avant le démarrage du service : paire RSA 4096 bits, clé privée chiffrée en AES-256 avec une passphrase aléatoire (`openssl rand`), dans un dossier privé en mémoire (`/dev/shm` si disponible), déposée par `put-secret-value --secret-string file://…` (aucune valeur dans les arguments de commande ni à l'écran), puis effacée à la sortie, même en échec. `--skip-if-exists` le rend idempotent ; sans option, il fait une rotation.
- **Injection par variables, par contenu.** La définition de tâche lit les trois secrets dans son bloc `secrets` : `JWT_SECRET_KEY` et `JWT_PUBLIC_KEY` reçoivent le PEM lui-même. Lexik accepte un chemin ou un contenu (`is_file()` décide) : la configuration reste la même dans tous les environnements, aucun fichier n'est écrit dans le conteneur.
- **Moindre privilège.** Le rôle d'exécution ECS reçoit `secretsmanager:GetSecretValue` sur ces trois ARN seulement (déclaration `JwtSecrets`, distincte des autres secrets). Ils sont chiffrés avec la clé gérée par AWS (`aws/secretsmanager`) : pas de CMK, donc pas de `kms:Decrypt`. Le rôle de tâche (le code applicatif) n'a aucun accès à Secrets Manager.
- **Aucune clé dans l'image.** `.dockerignore` exclut `config/jwt` et tout fichier `.pem`, `.key`, `.p12`, `.pfx` ; le job CI `image` lance `docker/prod/check-no-keys.sh`, qui exporte le système de fichiers des images et échoue sur un tel fichier ou sur une clé privée PEM (en-tête suivi de son contenu), quel que soit son nom.

## Alternatives

- **`aws_secretsmanager_secret_version` alimenté par la ressource `tls_private_key`** : tout dans Terraform, mais la clé privée en clair dans l'état, exactement ce qu'on veut éviter.
- **Valeur saisie en variable Terraform sensible** (`sensitive = true`) : masquée dans les sorties, mais écrite en clair dans l'état.
- **Attributs write-only** (`secret_string_wo`, Terraform ≥ 1.11) : la valeur ne serait pas stockée dans l'état, mais elle passerait encore par Terraform (variable, fichier ou générateur éphémère) et la rotation demanderait d'incrémenter une version à la main. Le script garde la clé hors de tout outil autre qu'openssl et l'AWS CLI.
- **Clés dans l'image** ou dans un volume : la clé voyagerait avec chaque copie de l'image (ECR, caches CI, postes) ; exclu par principe.
- **Fichier écrit au démarrage du conteneur** (entrypoint qui recopie la variable dans `config/jwt/`) : inutile puisque Lexik accepte le contenu, et une clé sur disque de plus.
- **SSM Parameter Store (SecureString)** : gratuit, mais un second service de secrets à côté de Secrets Manager, déjà utilisé et compris par ECS.

## Conséquences

- Ordre de mise en place obligatoire : `terraform apply` (service à 0 tâche) → `jwt-keys.sh` → images et démarrage du service (README de l'infra). Une tâche démarrée avant le dépôt des valeurs échoue (`ResourceInitializationError`), comme la tâche de migration du déploiement continu.
- Une rotation (`jwt-keys.sh` sans option) invalide tous les access tokens émis (15 minutes au plus), pas les refresh tokens. Les tâches lisant les secrets à leur démarrage, elle ne prend effet qu'au déploiement suivant (`aws ecs update-service --force-new-deployment`) ; entre-temps, des tâches d'ancienne et de nouvelle génération peuvent coexister brièvement pendant le roulement.
- `terraform destroy` supprime les secrets sans délai de récupération : chaque nouvel environnement reçoit une nouvelle paire.
- Les valeurs des secrets JWT ne sont pas suivies par Terraform : une modification faite à la main dans la console n'apparaît dans aucun plan. C'est voulu ; l'historique des versions reste visible dans Secrets Manager.
- Coût : trois secrets de plus, 1,20 $ par mois.
