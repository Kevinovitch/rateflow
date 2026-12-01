# 0006. Infrastructure AWS décrite avec Terraform

## Statut

Accepté (RFL-5, appliqué à RFL-22). Partiellement remplacé par [0007](0007-deploiement-continu.md) (déploiement manuel).

## Contexte

RateFlow se déploie sur AWS ECS Fargate avec les deux images de production de l'ADR 0005, PostgreSQL et Redis. L'environnement sert à des démonstrations : il doit pouvoir être créé et détruit en quelques commandes, à l'identique, pour ne payer que les heures d'utilisation. Il faut aussi des secrets (`DATABASE_URL`, `REDIS_URL`, `APP_SECRET`) que personne n'a à saisir ni à recopier, et un coût d'environnement allumé qui reste modeste.

## Décision

- **Terraform** (≥ 1.6, fournisseur `hashicorp/aws` `~> 5.100`, versions figées par `.terraform.lock.hcl`). L'état vit dans un bucket S3 versionné, chiffré et privé, verrouillé par une table DynamoDB, tous deux créés par `infra/bootstrap` (état local, appliqué une fois par compte). Le backend de `infra/prod` est partiel : le nom du bucket, qui contient l'ID de compte, est fourni à l'init.
- **Un fichier par domaine, sans module** (`network.tf`, `security.tf`, `ecr.tf`, `alb.tf`, `ecs.tf`, `rds.tf`, `redis.tf`, `secrets.tf`, `logs.tf`...) : un seul environnement, une seule instance de chaque brique ; un module n'aurait aucun second appelant (KISS). Pas de module tiers non plus : chaque ressource et chaque argument restent lisibles dans le dépôt.
- **Réseau sans NAT Gateway** : RDS et ElastiCache sont dans des sous-réseaux privés sans route vers Internet ; l'ALB et les tâches Fargate sont dans les sous-réseaux publics, les tâches avec une IP publique pour joindre ECR, Secrets Manager et CloudWatch. L'entrée des tâches reste fermée par les groupes de sécurité, chaînés de bout en bout : Internet → ALB (80) → tâches (8080) → RDS (5432) et Redis (6379), la sortie des tâches limitée à HTTPS et à ces deux ports.
- **Secrets générés par Terraform** (`random_password`) et stockés dans Secrets Manager, un secret par variable, injectés dans le conteneur `app` par la définition de tâche. Le rôle d'exécution ne lit que ces trois secrets, ne tire que les deux dépôts ECR et n'écrit que dans les deux groupes de journaux. Connexions chiffrées : `sslmode=require` vers PostgreSQL, `rediss://` vers Redis (chiffrement en transit et au repos).
- **Destroy propre** : `deletion_protection = false` et `skip_final_snapshot` sur RDS, `force_delete` sur ECR, `recovery_window_in_days = 0` sur les secrets. Seul le bucket d'état est protégé (`prevent_destroy`).

## Alternatives

- **NAT Gateway (une par AZ) et tâches en sous-réseaux privés** : la cible pour une vraie production, mais environ 37 $ par mois et par passerelle, plus que tout le calcul de l'environnement. **VPC endpoints** (ECR API et DKR, S3, Secrets Manager, Logs) : même bénéfice sans sortie Internet, mais environ 8 $ par mois et par endpoint d'interface et par AZ, et l'API de taux externe exigerait de toute façon une sortie.
- **Modules communautaires** (`terraform-aws-modules/vpc`, `ecs`...) : moins de code, mais des centaines de variables et de ressources conditionnelles pour en utiliser une fraction, et un niveau d'indirection de plus à la relecture.
- **CloudFormation, CDK ou Pulumi** : CloudFormation est verbeux et propre à AWS ; CDK et Pulumi mêlent un langage de programmation à la description, plus que nécessaire ici. Terraform est le standard le plus répandu et se valide en CI sans compte AWS.
- **Secrets saisis à la main** (console ou `aws secretsmanager put-secret-value`) : ils resteraient hors de l'état, mais l'environnement ne se recréerait plus en une commande, et chaque recréation demanderait une manipulation.
- **SSM Parameter Store** (`SecureString`, gratuit en standard) : viable, mais Secrets Manager est l'intégration de référence d'ECS et permettra la rotation des mots de passe RDS.

## Conséquences

- **Contrepartie des secrets générés** : leurs valeurs figurent en clair dans l'état Terraform. L'état est donc aussi sensible que les secrets : bucket chiffré, privé, accessible uniquement en TLS, et lecture réservée aux administrateurs du compte.
- **Contrepartie du réseau sans NAT** : chaque tâche a une IP publique (facturée, et exposée si un groupe de sécurité s'ouvrait par erreur) ; passer en privé demandera NAT ou endpoints, sans toucher au reste.
- Pas de HTTPS ni de domaine : l'ALB écoute en HTTP sur son nom DNS AWS. Un certificat ACM et un listener 443 viendront avec le domaine.
- Le déploiement est manuel (`make prod-push` puis `terraform apply -var image_tag=...`) ; le déploiement continu (OIDC GitHub) fera l'objet d'un ticket dédié.
- Le schéma de base n'est pas créé : `/health` (`SELECT 1`) répond sans migration, pas les fonctionnalités qui lisent les tables.

## Compromis et cible

| Compromis actuel | Pourquoi | Cible |
|---|---|---|
| **`sslmode=require`** plutôt que `verify-full` vers PostgreSQL | La connexion est chiffrée, mais le serveur n'est pas authentifié. Acceptable dans un VPC privé, sans dépendre du bundle CA RDS. | Ajouter le bundle CA RDS (`global-bundle.pem`) à l'image `app` et passer à `sslmode=verify-full&sslrootcert=...`. |
| **Redis sans AUTH token**, protégé uniquement par le groupe de sécurité (6379 depuis les tâches) | Pas de secret de plus à gérer ; le chiffrement en transit et au repos est actif. | AUTH token ou RBAC ElastiCache (utilisateurs et groupes d'utilisateurs), avec identifiants générés et stockés dans Secrets Manager et injectés dans `REDIS_URL`. |
| **Verrouillage de l'état par DynamoDB**, déprécié depuis Terraform 1.10 | Compatible avec Terraform ≥ 1.6, la version minimale déclarée. | `use_lockfile = true` sur le backend S3 (verrou natif), relèvement de la version minimale à 1.10 et suppression de la table. |
| **Coût d'environ 75 $ par mois** s'il reste allumé (ALB, RDS, ElastiCache, IPv4 publiques et Fargate en tête ; détail dans `infra/README.md`) | Gabarits minimaux, sans NAT ni haute disponibilité. | Exécuter `terraform destroy` entre deux démos : une démo de quelques heures coûte moins d'un dollar, et seul le socle de l'état (quelques centimes) reste en place. |
