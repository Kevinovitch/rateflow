#!/usr/bin/env bash
# Déploiement continu de RateFlow sur ECS (RFL-23, docs/adr/0007-deploiement-continu.md).
# Lancé par le job CI « deploy » après un push sur main, avec les identifiants temporaires du
# rôle rateflow-github-deploy (OIDC). Lançable à la main avec des identifiants équivalents.
#
#   1. environnement détruit (service absent ou inactif) : avertissement et fin en succès ;
#   2. images rateflow-app et rateflow-web construites et poussées avec le tag TAG (make prod-push),
#      sauf celles déjà présentes dans ECR (relance idempotente, tags immuables) ;
#   3. nouvelle révision de la définition de tâche, copiée de celle du service, images remplacées ;
#   4. migrations dans une tâche ponctuelle de cette révision, échec si leur code de sortie != 0 ;
#   5. service mis à jour vers cette révision, attente de sa stabilité (circuit breaker : rollback) ;
#   6. GET /health sur l'ALB, échec si la réponse n'est pas 200.
set -euo pipefail

AWS_REGION="${AWS_REGION:-eu-west-3}"
NAME="${NAME:-rateflow}"
TAG="${TAG:-$(git rev-parse --short HEAD)}"
CLUSTER="$NAME"
SERVICE="$NAME"
MIGRATION_COMMAND='["bin/console", "doctrine:migrations:migrate", "--no-interaction", "--allow-no-migration"]'

export AWS_REGION AWS_DEFAULT_REGION="$AWS_REGION"

log() { printf '\n== %s\n' "$*"; }
error() { printf '::error::%s\n' "$*"; exit 1; }
summary() { if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then printf '%s\n' "$*" >> "$GITHUB_STEP_SUMMARY"; fi; }

# 1. Environnement présent ? Un cluster absent lève ClusterNotFoundException, un service absent
# n'apparaît pas dans « services » ; toute autre erreur (droits, réseau) fait échouer le job.
log "Service $SERVICE du cluster $CLUSTER"
if ! service_json=$(aws ecs describe-services --cluster "$CLUSTER" --services "$SERVICE" \
    --query 'services[0]' --output json 2>&1); then
    if grep -q ClusterNotFoundException <<< "$service_json"; then
        service_json=null
    else
        printf '%s\n' "$service_json" >&2
        error "Lecture du service ECS $SERVICE impossible"
    fi
fi

status=$(jq -r '.status // "ABSENT"' <<< "$service_json")
if [ "$status" != ACTIVE ]; then
    echo "::warning::environnement détruit, déploiement ignoré (service ECS $SERVICE : $status)"
    summary "Environnement détruit (service ECS \`$SERVICE\` : $status) : déploiement ignoré."
    exit 0
fi

current_task_definition=$(jq -r '.taskDefinition' <<< "$service_json")
network_configuration=$(jq -c '.networkConfiguration' <<< "$service_json")
desired_count=$(jq -r '.desiredCount' <<< "$service_json")
echo "Révision en service : $current_task_definition ($desired_count tâche(s))"

# 2. Images : mêmes cibles et même Dockerfile que le déploiement manuel. Les tags étant immuables,
# une image déjà poussée (relance du job, push précédent interrompu) n'est pas repoussée.
# Seule ImageNotFoundException signifie « absente » ; toute autre erreur fait échouer le job.
image_exists() {
    local output
    if output=$(aws ecr describe-images --repository-name "$NAME-$1" --image-ids imageTag="$TAG" \
        --query 'imageDetails[0].imageDigest' --output text 2>&1); then
        return 0
    fi
    if grep -q ImageNotFoundException <<< "$output"; then
        return 1
    fi
    printf '%s\n' "$output" >&2
    error "Lecture du dépôt ECR $NAME-$1 impossible"
}

log "Images $NAME-app et $NAME-web, tag $TAG"
missing_images=()
for image in app web; do
    if image_exists "$image"; then
        echo "$NAME-$image:$TAG existe déjà dans ECR : image conservée, pas de nouveau push"
    else
        missing_images+=("$image")
    fi
done
if [ "${#missing_images[@]}" -eq 0 ]; then
    echo "Les deux images du tag $TAG existent déjà (relance) : build et push ignorés"
    summary "Images du tag \`$TAG\` déjà présentes dans ECR : build et push ignorés."
else
    make prod-push TAG="$TAG" AWS_REGION="$AWS_REGION" PROD_IMAGES="${missing_images[*]}"
fi

# 3. Nouvelle révision : copie de la révision en service (rôles, secrets, journaux...), seules
# les images changent. Les champs en lecture seule de la réponse sont retirés avant l'envoi.
log "Nouvelle révision de la définition de tâche"
account=$(aws sts get-caller-identity --query Account --output text)
registry="$account.dkr.ecr.$AWS_REGION.amazonaws.com"
task_definition_input=$(
    aws ecs describe-task-definition --task-definition "$current_task_definition" \
        --query taskDefinition --output json \
    | jq --arg registry "$registry" --arg name "$NAME" --arg tag "$TAG" '
        del(.taskDefinitionArn, .revision, .status, .requiresAttributes, .compatibilities,
            .registeredAt, .registeredBy, .deregisteredAt)
        | .containerDefinitions |= map(
            if .name == "app" or .name == "web"
            then .image = "\($registry)/\($name)-\(.name):\($tag)"
            else . end)'
)
new_task_definition=$(aws ecs register-task-definition --cli-input-json "$task_definition_input" \
    --query taskDefinition.taskDefinitionArn --output text)
echo "Révision enregistrée : $new_task_definition"

# 4. Migrations, avant la mise à jour du service : même réseau que le service (sous-réseaux
# publics, groupe de sécurité des tâches qui ouvre RDS et Redis), commande remplacée sur app.
# Le conteneur app étant essentiel, la tâche s'arrête dès la fin des migrations.
log "Migrations"
overrides=$(jq -cn --argjson command "$MIGRATION_COMMAND" \
    '{containerOverrides: [{name: "app", command: $command}]}')
run_task=$(aws ecs run-task --cluster "$CLUSTER" --task-definition "$new_task_definition" \
    --launch-type FARGATE --network-configuration "$network_configuration" \
    --overrides "$overrides" --started-by github-deploy --output json)
migration_task=$(jq -r '.tasks[0].taskArn // empty' <<< "$run_task")
if [ -z "$migration_task" ]; then
    jq '.failures' <<< "$run_task" >&2
    error "Tâche de migration non démarrée"
fi
echo "Tâche de migration : $migration_task"

aws ecs wait tasks-stopped --cluster "$CLUSTER" --tasks "$migration_task"
migration=$(aws ecs describe-tasks --cluster "$CLUSTER" --tasks "$migration_task" \
    --query 'tasks[0]' --output json)
exit_code=$(jq -r '.containers[] | select(.name == "app") | .exitCode // "absent"' <<< "$migration")
echo "Code de sortie des migrations : $exit_code"
if [ "$exit_code" != 0 ]; then
    jq -r '"Arrêt : \(.stoppedReason // "inconnu")"' <<< "$migration"
    echo "Journaux : aws logs tail /ecs/$NAME/app --region $AWS_REGION --since 30m"
    error "Les migrations ont échoué (code de sortie : $exit_code) ; service inchangé"
fi

# 5. Mise à jour du service ; si les nouvelles tâches ne deviennent pas saines, le circuit
# breaker revient à la révision précédente : le service redevient stable, mais sur l'ancienne
# révision, d'où la vérification du déploiement principal après l'attente.
log "Mise à jour du service"
aws ecs update-service --cluster "$CLUSTER" --service "$SERVICE" \
    --task-definition "$new_task_definition" --query service.serviceArn --output text
aws ecs wait services-stable --cluster "$CLUSTER" --services "$SERVICE"

primary=$(aws ecs describe-services --cluster "$CLUSTER" --services "$SERVICE" \
    --query "services[0].deployments[?status=='PRIMARY'] | [0]" --output json)
primary_task_definition=$(jq -r '.taskDefinition' <<< "$primary")
rollout_state=$(jq -r '.rolloutState // "inconnu"' <<< "$primary")
echo "Déploiement principal : $primary_task_definition ($rollout_state)"
if [ "$primary_task_definition" != "$new_task_definition" ] || [ "$rollout_state" != COMPLETED ]; then
    error "Déploiement de $new_task_definition non abouti (circuit breaker : retour à la révision précédente)"
fi

# 6. Vérification publique, à travers l'ALB
if [ "$desired_count" = 0 ]; then
    echo "::warning::service à 0 tâche : vérification de /health ignorée"
    summary "Révision \`$new_task_definition\` déployée (tag \`$TAG\`), service à 0 tâche."
    exit 0
fi

log "Vérification de /health"
alb_dns=$(aws elbv2 describe-load-balancers --names "$NAME" \
    --query 'LoadBalancers[0].DNSName' --output text)
url="http://$alb_dns/health"
code=000
for attempt in 1 2 3 4 5; do
    code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 "$url" || true)
    echo "Tentative $attempt : $url → HTTP $code"
    [ "$code" = 200 ] && break
    sleep 5
done
if [ "$code" != 200 ]; then
    error "$url répond $code au lieu de 200"
fi
curl -s --max-time 10 "$url"
echo

summary "Révision \`$new_task_definition\` déployée (tag \`$TAG\`) : [$url]($url) répond 200."
