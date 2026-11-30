# Infrastructure AWS (Terraform)

Environnement de démonstration de RateFlow sur AWS (`eu-west-3`, Paris) : ECS Fargate derrière un ALB, PostgreSQL 16 (RDS), Redis 7 (ElastiCache), secrets dans Secrets Manager. Les choix sont expliqués dans l'[ADR 0006](../docs/adr/0006-infrastructure-terraform.md).

> **Coût** : environ 75 $ par mois s'il reste allumé (détail plus bas), soit 0,10 $ de l'heure. **Détruire l'environnement après chaque démo** (`terraform destroy`, étape 6) ; seul le socle de l'état (quelques centimes) reste en place.

## Arborescence

| Répertoire | Rôle | État |
|---|---|---|
| `bootstrap/` | Bucket S3 de l'état (versionné, chiffré, privé, `prevent_destroy`) et table DynamoDB de verrouillage | Local, gitignoré ; appliqué une fois par compte |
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

**1. Socle de l'état** (une seule fois par compte)

```bash
terraform -chdir=infra/bootstrap init
terraform -chdir=infra/bootstrap apply
```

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

**4. Images** : construit `rateflow-app:prod` et `rateflow-web:prod`, se connecte à ECR et pousse les deux images avec le tag `TAG` (SHA git court par défaut). Les tags sont immuables : pousser deux fois le même tag échoue, il faut un nouveau commit (ou `make prod-push TAG=...`).

```bash
make prod-push
```

**5. Démarrage du service puis vérification**

```bash
terraform -chdir=infra/prod apply -var image_tag="$TAG"
aws ecs wait services-stable --region eu-west-3 \
  --cluster "$(terraform -chdir=infra/prod output -raw ecs_cluster_name)" \
  --services "$(terraform -chdir=infra/prod output -raw ecs_service_name)"
curl -i "$(terraform -chdir=infra/prod output -raw alb_url)/health"
```

Réponse attendue : `200` et `{"status":"ok","checks":{"database":"ok","redis":"ok"}}`. En cas d'échec, les journaux sont dans CloudWatch (`/ecs/rateflow/app` et `/ecs/rateflow/web`) :

```bash
aws logs tail /ecs/rateflow/app --region eu-west-3 --since 15m
```

Une nouvelle version se déploie de la même façon : nouveau commit, `make prod-push`, puis `terraform apply -var image_tag=<nouveau SHA>`. Si les nouvelles tâches ne deviennent pas saines, le *circuit breaker* revient à la révision précédente.

**6. Destruction** (après chaque démo)

```bash
terraform -chdir=infra/prod destroy -var image_tag="$TAG"
```

Tout est supprimé sans reste : dépôts ECR vidés (`force_delete`), secrets effacés sans délai de récupération, base sans instantané final. Le socle `bootstrap/` est conservé (bucket protégé par `prevent_destroy`) ; le supprimer demande de retirer cette protection et de vider le bucket versionné, ce qui efface l'historique de l'état.

## Vérifications locales

```bash
make tf-fmt        # formate infra/
make tf-validate   # fmt -check, puis init -backend=false et validate sur bootstrap et prod
make tf-lint       # TFLint (règles Terraform recommandées et règles AWS)
```

Le job CI `terraform` exécute les mêmes contrôles, sans identifiant AWS. Les versions des fournisseurs sont figées par les `.terraform.lock.hcl` (versionnés, empreintes pour Linux, macOS et Windows).

## Coût mensuel estimé

Ordre de grandeur pour un environnement allumé en permanence (730 h), tarifs à la demande `eu-west-3` en dollars, hors niveau gratuit et hors trafic. À confirmer avec le [calculateur AWS](https://calculator.aws/).

| Ressource | Hypothèse | ≈ $/mois |
|---|---|---|
| ALB | Heure d'ALB + LCU minimal | 20 |
| RDS PostgreSQL | `db.t4g.micro` mono-AZ + 20 Go gp3 (sauvegarde d'un jour incluse) | 16 |
| ElastiCache Redis | `cache.t4g.micro`, un nœud | 13 |
| Adresses IPv4 publiques | 3 × 0,005 $/h (2 pour l'ALB, 1 pour la tâche) | 11 |
| ECS Fargate | 1 tâche, 0,25 vCPU et 0,5 Go, x86 | 10 |
| Secrets Manager | 3 secrets × 0,40 $ | 1,2 |
| ECR, CloudWatch Logs | Quelques images, rétention 7 jours | < 1 |
| S3 et DynamoDB (état) | Quelques Ko, à la requête | < 0,1 |
| **Total** | | **≈ 75** |

Une démo de quelques heures coûte donc moins d'un dollar, à condition de détruire l'environnement ensuite. Pas de NAT Gateway (environ 37 $ par mois de plus par passerelle) : voir l'ADR 0006.
