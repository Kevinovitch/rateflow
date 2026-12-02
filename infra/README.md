# Infrastructure AWS (Terraform)

Environnement de démonstration de RateFlow sur AWS (`eu-west-3`, Paris) : ECS Fargate derrière un ALB, PostgreSQL 16 (RDS), Redis 7 (ElastiCache), secrets dans Secrets Manager. Les choix sont expliqués dans l'[ADR 0006](../docs/adr/0006-infrastructure-terraform.md).

> **Coût** : environ 76 $ par mois s'il reste allumé (détail plus bas), soit 0,10 $ de l'heure. **Détruire l'environnement après chaque démo** (`terraform destroy`, étape 7) ; seul le socle de l'état (quelques centimes) reste en place.

## Arborescence

| Répertoire | Rôle | État |
|---|---|---|
| `bootstrap/` | Bucket S3 de l'état (versionné, chiffré, privé, `prevent_destroy`), table DynamoDB de verrouillage, fournisseur OIDC GitHub et rôle de déploiement continu `rateflow-github-deploy` | Local, gitignoré ; appliqué une fois par compte, conservé entre les démos |
| `scripts/deploy.sh` | Déploiement continu (job CI `deploy`, [ADR 0007](../docs/adr/0007-deploiement-continu.md)) | |
| `scripts/jwt-keys.sh` | Génération des clés JWT et dépôt dans Secrets Manager ([ADR 0018](../docs/adr/0018-cles-jwt-dans-secrets-manager.md)) | |
| `prod/` | Réseau, ECR, ALB, ECS, RDS, ElastiCache, secrets, journaux : un fichier par domaine | Distant (S3 + DynamoDB) |

```
Internet ─80─▶ ALB (sous-réseaux publics) ─8080─▶ tâche Fargate (sous-réseau public, IP publique)
                                                   ├─ web : nginx :8080
                                                   └─ app : PHP-FPM :9000 ─┬─5432─▶ RDS PostgreSQL (privé)
                                                                           └─6379─▶ ElastiCache Redis TLS (privé)
```

## Prérequis

- Un compte AWS et des identifiants avec les droits d'administration de ces services (profil AWS CLI : `aws sts get-caller-identity` doit répondre).
- AWS CLI v2, Docker, `make`.
- Terraform ≥ 1.6 (CI et `make tf-validate` : 1.17.2). Sans Terraform installé, `make tf-fmt`, `make tf-validate` et `make tf-lint` passent par les images Docker épinglées ; les commandes `init`, `apply` et `destroy` ci-dessous demandent en revanche un Terraform local, qui utilise vos identifiants AWS.
- Les images sont construites pour `linux/amd64` (la tâche déclare `X86_64`) : sur un Mac Apple Silicon, `make prod-build` produirait des images arm64 inutilisables telles quelles.

## Déployer

Toutes les commandes partent de la racine du dépôt.

**1. Socle** (une seule fois par compte) : état distant, fournisseur OIDC GitHub et rôle de déploiement. `github_oidc_sub_prefix` (préfixe immuable du claim sub OIDC du dépôt autorisé à déployer, `repo:<propriétaire>@<id>/<dépôt>@<id>`) n'a pas de valeur par défaut : elle vient de `terraform.tfvars`, gitignoré. Le dépôt utilise les sujets OIDC immuables de GitHub ([ADR 0007](../docs/adr/0007-deploiement-continu.md)) : la valeur est le champ `sub_claim_prefix` renvoyé par l'API, à vérifier avant l'apply.

```bash
gh api repos/Kevinovitch/rateflow/actions/oidc/customization/sub   # use_immutable_subject: true, sub_claim_prefix
cp infra/bootstrap/terraform.tfvars.example infra/bootstrap/terraform.tfvars   # reporter sub_claim_prefix
terraform -chdir=infra/bootstrap init
terraform -chdir=infra/bootstrap apply
terraform -chdir=infra/bootstrap output -raw deploy_role_arn
```

Puis, dans GitHub (*Settings → Environments*), créer l'environnement **`production`** :

- *Deployment branches and tags* : **Selected branches and tags**, règle `main` seulement. Le rôle fait confiance au sub `<sub_claim_prefix>:environment:production` : c'est cette règle qui réserve le déploiement à `main` ;
- *Environment variables* : `AWS_DEPLOY_ROLE_ARN` = la sortie `deploy_role_arn` ci-dessus. C'est une variable, pas un secret : l'ARN ne donne aucun droit sans jeton OIDC du dépôt.

**2. Initialisation de prod** : le nom du bucket (qui contient l'ID de compte) est fourni à l'init, jamais versionné.

```bash
echo "bucket = \"$(terraform -chdir=infra/bootstrap output -raw state_bucket)\"" > infra/prod/backend.hcl
terraform -chdir=infra/prod init -backend-config=backend.hcl
```

**3. Première application, sans tâche** : les dépôts ECR doivent exister avant d'y pousser les images. RDS et ElastiCache prennent 10 à 15 minutes à créer.

```bash
TAG=$(git rev-parse --short HEAD)
terraform -chdir=infra/prod apply -var image_tag="$TAG" -var desired_count=0
```

**4. Clés JWT** : Terraform a créé les secrets `rateflow/prod/JWT_SECRET_KEY`, `JWT_PUBLIC_KEY` et `JWT_PASSPHRASE` sans valeur, pour que la clé de signature n'apparaisse jamais dans l'état ([ADR 0018](../docs/adr/0018-cles-jwt-dans-secrets-manager.md)). Le script génère une paire RS256 chiffrée et sa passphrase, les dépose dans ces secrets et efface les fichiers locaux ; il n'affiche aucune valeur. **À faire avant tout démarrage de tâche** (service ou migrations) : une tâche dont un secret n'a pas de valeur ne démarre pas.

```bash
infra/scripts/jwt-keys.sh --skip-if-exists
```

`--skip-if-exists` ne touche pas à des clés déjà déposées (relance sans effet). Il demande `openssl`, l'AWS CLI et les droits `secretsmanager:ListSecretVersionIds` et `secretsmanager:PutSecretValue` sur ces secrets ; le préfixe `rateflow` (variable Terraform `name`) se change avec `RATEFLOW_NAME`.

**5. Images** : construit `rateflow-app:prod` et `rateflow-web:prod`, se connecte à ECR et pousse les deux images avec le tag `TAG` (SHA git court par défaut). Les tags sont immuables : pousser deux fois le même tag échoue, il faut un nouveau commit (ou `make prod-push TAG=...`).

```bash
make prod-push
```

**6. Démarrage du service puis vérification**

```bash
terraform -chdir=infra/prod apply -var image_tag="$TAG"
aws ecs wait services-stable --region eu-west-3 \
  --cluster "$(terraform -chdir=infra/prod output -raw ecs_cluster_name)" \
  --services "$(terraform -chdir=infra/prod output -raw ecs_service_name)"
curl -i "$(terraform -chdir=infra/prod output -raw alb_url)/health"
```

Réponse attendue : `200` et `{"status":"ok","checks":{"database":"ok","redis":"ok"}}`. Les clés JWT se vérifient par une inscription puis une connexion, qui doit renvoyer `token` et `refresh_token`, une fois les migrations appliquées (premier passage du déploiement continu, ou `scripts/deploy.sh` à la main) :

```bash
ALB="$(terraform -chdir=infra/prod output -raw alb_url)"
curl -s -X POST "$ALB/api/v1/register" -H 'Content-Type: application/json' -d '{"email":"demo@example.com","password":"<mot de passe>"}'
curl -s -X POST "$ALB/api/v1/login" -H 'Content-Type: application/json' -d '{"email":"demo@example.com","password":"<mot de passe>"}'
```

En cas d'échec, les journaux sont dans CloudWatch (`/ecs/rateflow/app` et `/ecs/rateflow/web`) :

```bash
aws logs tail /ecs/rateflow/app --region eu-west-3 --since 15m
```

### Nouvelles versions : déploiement continu

Une fois l'environnement créé, chaque push sur `main` est déployé par le job CI `deploy` après les tests `unit`, `integration`, `functional` et le contrôle de l'image `image` ([ADR 0007](../docs/adr/0007-deploiement-continu.md), étapes dans [`scripts/deploy.sh`](scripts/deploy.sh)) :

1. images poussées avec le tag SHA court (`make prod-push`), sauf si elles existent déjà dans ECR : une relance du job ne reconstruit ni ne repousse rien (message « build et push ignorés ») ;
2. nouvelle révision de la définition de tâche, copiée de celle en service, images remplacées ;
3. migrations Doctrine dans une tâche ponctuelle de cette révision : en cas d'échec, le service n'est pas touché ;
4. mise à jour du service, attente de sa stabilité, puis `GET /health` sur l'ALB (200 attendu).

Si les nouvelles tâches ne deviennent pas saines, le *circuit breaker* revient à la révision précédente et le job échoue. Environnement détruit : le job affiche l'avertissement « environnement détruit, déploiement ignoré » et réussit.

Le service ignore désormais `task_definition` côté Terraform (`ignore_changes`) : **`terraform apply -var image_tag=...` ne déploie plus**, il ne ramène pas non plus une image plus ancienne. Une modification de la définition de tâche faite dans Terraform (variables, secrets, CPU, mémoire) n'est pas reprise par le déploiement suivant, qui copie la révision en service : la basculer à la main avec `aws ecs update-service --task-definition <révision Terraform>`, puis pousser un commit pour revenir aux images courantes. `make prod-push` puis `scripts/deploy.sh` restent utilisables à la main, avec des identifiants AWS suffisants.

### Rotation des clés JWT

```bash
infra/scripts/jwt-keys.sh
aws ecs update-service --region eu-west-3 --cluster rateflow --service rateflow --force-new-deployment
```

Sans option, le script remplace la paire et la passphrase. Les tâches lisant leurs secrets au démarrage, la nouvelle paire n'est prise en compte qu'au redéploiement ; les access tokens émis avec l'ancienne deviennent invalides (15 minutes au plus), les refresh tokens restent valables.

**7. Destruction** (après chaque démo)

```bash
terraform -chdir=infra/prod destroy -var image_tag="$TAG"
```

Tout est supprimé sans reste : dépôts ECR vidés (`force_delete`), secrets effacés sans délai de récupération (clés JWT comprises : le prochain environnement en reçoit de nouvelles), base sans instantané final. Le socle `bootstrap/` est conservé (bucket protégé par `prevent_destroy`) ; le supprimer demande de retirer cette protection et de vider le bucket versionné, ce qui efface l'historique de l'état.

## Vérifications locales

```bash
make tf-fmt        # formate infra/
make tf-validate   # fmt -check, puis init -backend=false et validate sur bootstrap et prod
make tf-lint       # TFLint (règles Terraform recommandées et règles AWS)
```

`make tf-validate` lance aussi `terraform test` sur `bootstrap` (rôle de déploiement) et `prod` (descriptions des security groups, secrets JWT sans valeur dans Terraform), sur un fournisseur simulé. Le job CI `terraform` exécute les mêmes contrôles, sans identifiant AWS. Les versions des fournisseurs sont figées par les `.terraform.lock.hcl` (versionnés, empreintes pour Linux, macOS et Windows).

## Coût mensuel estimé

Ordre de grandeur pour un environnement allumé en permanence (730 h), tarifs à la demande `eu-west-3` en dollars, hors niveau gratuit et hors trafic. À confirmer avec le [calculateur AWS](https://calculator.aws/).

| Ressource | Hypothèse | ≈ $/mois |
|---|---|---|
| ALB | Heure d'ALB + LCU minimal | 20 |
| RDS PostgreSQL | `db.t4g.micro` mono-AZ + 20 Go gp3 (sauvegarde d'un jour incluse) | 16 |
| ElastiCache Redis | `cache.t4g.micro`, un nœud | 13 |
| Adresses IPv4 publiques | 3 × 0,005 $/h (2 pour l'ALB, 1 pour la tâche) | 11 |
| ECS Fargate | 1 tâche, 0,25 vCPU et 0,5 Go, x86 | 10 |
| Secrets Manager | 6 secrets × 0,40 $ (dont 3 pour les clés JWT) | 2,4 |
| ECR, CloudWatch Logs | Quelques images, rétention 7 jours | < 1 |
| S3 et DynamoDB (état) | Quelques Ko, à la requête | < 0,1 |
| **Total** | | **≈ 76** |

Une démo de quelques heures coûte donc moins d'un dollar, à condition de détruire l'environnement ensuite. Pas de NAT Gateway (environ 37 $ par mois de plus par passerelle) : voir l'ADR 0006.
