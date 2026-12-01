# 0007. Déploiement continu depuis GitHub Actions

## Statut

Accepté (RFL-23). Remplace partiellement [0006](0006-infrastructure-terraform.md) (déploiement manuel).

## Contexte

Jusqu'ici, une nouvelle version partait à la main : `make prod-push` avec des identifiants AWS personnels, puis `terraform apply -var image_tag=...`. Chaque commit sur `main` doit maintenant être déployé automatiquement une fois les tests passés, sans clé AWS stockée dans GitHub, en appliquant les migrations du schéma avant que le nouveau code serve du trafic. L'environnement est par ailleurs détruit entre deux démos (ADR 0006) : un push sur `main` doit rester vert quand il n'y a rien à déployer.

## Décision

- **Fédération OIDC** : le job `deploy` de `.github/workflows/ci.yml` échange son jeton OIDC GitHub contre des identifiants temporaires (`aws-actions/configure-aws-credentials`) en assumant le rôle `rateflow-github-deploy`. La confiance exige l'audience `sts.amazonaws.com` et le sub `repo:<propriétaire>/<dépôt>:environment:production`. Un job qui déclare un environnement reçoit ce sub, et non `…:ref:refs/heads/main` : la restriction à `main` est portée par la règle de branche de déploiement de l'environnement GitHub `production`. L'ARN du rôle n'est pas un secret : c'est la variable d'environnement GitHub `AWS_DEPLOY_ROLE_ARN`.
- **Rôle et fournisseur OIDC dans `infra/bootstrap`** (état local, permanent), et non dans `infra/prod` : ils doivent survivre au `terraform destroy` de chaque démo, et le rôle ne peut pas dépendre de l'état qu'il sert à faire évoluer. Sa politique, au moindre privilège, construit les ARN à partir du compte, de la région et des noms (les ressources de prod n'existent pas forcément) : push et `ecr:DescribeImages` (présence d'un tag) sur les deux dépôts ECR, lecture et mise à jour du service `rateflow`, `RunTask` de la famille `rateflow` sur le seul cluster `rateflow`, `DescribeTasks`, `iam:PassRole` des deux rôles ECS limité à `ecs-tasks.amazonaws.com`. `ecr:GetAuthorizationToken`, `ecs:RegisterTaskDefinition`, `ecs:DescribeTaskDefinition` et `elasticloadbalancing:DescribeLoadBalancers` n'acceptent pas de restriction par ressource (`*`).
- **Job dans `ci.yml`**, après `unit`, `integration`, `functional` et `image` (taille et smoke test de l'image de production), sur push vers `main` uniquement : `needs` ne relie que des jobs d'un même workflow. Un workflow séparé déclenché par `workflow_run` ajouterait une indirection (statut, SHA et branche à revérifier) sans rien apporter. Concurrence `deploy` sans annulation ; le workflow lui-même n'annule plus une exécution en cours sur `main`, ce qui interromprait un déploiement.
- **Étapes dans `infra/scripts/deploy.sh`** (versionné, `set -euo pipefail`, shellcheck) plutôt qu'inline dans le YAML : relisible, et lançable à la main avec des identifiants équivalents. Les images sont construites et poussées par `make prod-push` (mêmes cibles, même Dockerfile, tag = SHA court).
- **Relance idempotente** : les tags ECR sont immuables, un second push du même tag échouerait. Le script interroge d'abord ECR (`ecr:DescribeImages`) : si les deux images du tag existent déjà, build et push sont ignorés avec un message explicite ; si une seule existe (push précédent interrompu), seule l'autre est poussée (`PROD_IMAGES`). Seule `ImageNotFoundException` vaut « absente » : toute autre erreur fait échouer le job.
- **Nouvelle révision copiée de celle du service** : seules les images changent ; rôles, secrets, journaux et ressources restent ceux que Terraform a décrits.
- **Migrations dans une tâche ponctuelle, avant la mise à jour du service** : `ecs run-task` de la nouvelle révision, même `networkConfiguration` que le service, commande du conteneur `app` remplacée par `bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration` (bundle `doctrine/doctrine-migrations-bundle`, ajouté pour l'occasion). Code de sortie non nul : échec, et le service n'est pas touché. Une seule exécution, quel que soit le nombre de tâches, et jamais à chaque démarrage de conteneur.
- **`lifecycle { ignore_changes = [task_definition] }`** sur `aws_ecs_service.main` : la révision en service appartient désormais au déploiement continu.
- **Environnement détruit** (cluster ou service absent, service non `ACTIVE`) : avertissement `::warning::` « environnement détruit, déploiement ignoré », et le job réussit.
- **Vérification et rollback** : `aws ecs wait services-stable`, puis contrôle que le déploiement principal porte bien la nouvelle révision (le *circuit breaker* ECS, avec `rollback = true`, revient seul à la révision précédente si les nouvelles tâches ne deviennent pas saines : le service redevient alors stable, mais sur l'ancienne révision). Enfin, `GET /health` sur le DNS de l'ALB doit répondre 200.

## Alternatives

- **Clés d'accès IAM en secrets GitHub** : permanentes, à faire tourner, exploitables si elles fuient. L'OIDC ne stocke rien et limite chaque session à un job.
- **`terraform apply -var image_tag=...` en CI** : il faudrait au rôle des droits sur toute l'infrastructure et l'accès à l'état, qui contient les secrets en clair (ADR 0006). Le déploiement n'a besoin que d'ECR et d'ECS.
- **`amazon-ecs-render-task-definition` et `amazon-ecs-deploy-task-definition`** : actions officielles, mais les migrations en tâche ponctuelle et le cas de l'environnement détruit demandent de toute façon un script ; mieux vaut un seul endroit lisible.
- **Migrations au démarrage du conteneur** : lancées par chaque tâche, en concurrence pendant un déploiement progressif, et un échec fait boucler le service au lieu d'arrêter le déploiement.

## Conséquences

- **`terraform apply` ne déploie plus** : changer `image_tag` enregistre une nouvelle révision Terraform, mais le service ne bascule pas dessus. Un changement de la définition de tâche dans Terraform (secrets, CPU, mémoire, variables) n'atteint donc le service qu'au déploiement suivant, qui copie la révision en service, pas celle de Terraform : à reporter à la main (`aws ecs update-service --task-definition`) dans ce cas. `image_tag` ne sert plus qu'à la création de l'environnement.
- **Recréation** : après un `terraform apply` complet, le premier push sur `main` déploie normalement. Un service à 0 tâche est mis à jour, mais `/health` n'est pas vérifié (avertissement).
- **Relance** : relancer le job d'un commit déjà poussé réutilise ses images (pas de rebuild) et reprend à la nouvelle révision et aux migrations. Une image du même tag ne peut pas être corrigée : un correctif passe par un nouveau commit.
- Les migrations doivent rester compatibles avec la version précédente du code, qui sert encore le trafic pendant le déploiement puis en cas de rollback : le *circuit breaker* ne revient pas sur le schéma.
