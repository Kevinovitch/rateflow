#!/usr/bin/env bash
# Clés JWT de production (RFL-44, docs/adr/0018-cles-jwt-dans-secrets-manager.md).
# Génère une paire RS256 (RSA 4096 bits, clé privée chiffrée en AES-256) et sa passphrase, les
# dépose dans les secrets créés par infra/prod (secrets.tf), puis efface les fichiers locaux.
# Aucune valeur n'est affichée ni passée en argument de commande : les fichiers temporaires sont
# lus par l'AWS CLI (file://), dans un dossier privé supprimé à la sortie, même en cas d'erreur.
#
#   infra/scripts/jwt-keys.sh                    génère et dépose une nouvelle paire (rotation)
#   infra/scripts/jwt-keys.sh --skip-if-exists   ne fait rien si les trois secrets ont déjà une valeur
#
# À lancer après « terraform apply » (secrets créés) et avant le démarrage du service (README).
# Une rotation invalide les access tokens émis ; les tâches lisant les secrets à leur démarrage,
# elle n'est prise en compte qu'au déploiement suivant (aws ecs update-service --force-new-deployment).
set -euo pipefail

AWS_REGION="${AWS_REGION:-eu-west-3}"
# Préfixe des secrets (variable Terraform « name »). Pas « NAME » : souvent définie par le shell
# (nom d'hôte sous WSL), elle viserait d'autres secrets
RATEFLOW_NAME="${RATEFLOW_NAME:-rateflow}"
KEY_BITS=4096
# Variables d'environnement de l'application (noms des secrets), dans l'ordre de dépôt
SECRETS=(JWT_PASSPHRASE JWT_SECRET_KEY JWT_PUBLIC_KEY)

export AWS_REGION AWS_DEFAULT_REGION="$AWS_REGION"

usage() { sed -n '2,13p' "$0" | sed 's/^# \{0,1\}//'; }
error() { printf 'Erreur : %s\n' "$*" >&2; exit 1; }

skip_if_exists=false
case "${1:-}" in
    '') ;;
    --skip-if-exists) skip_if_exists=true ;;
    -h|--help) usage; exit 0 ;;
    *) usage >&2; exit 2 ;;
esac

command -v aws > /dev/null || error "AWS CLI introuvable"
command -v openssl > /dev/null || error "openssl introuvable"

secret_id() { printf '%s/prod/%s' "$RATEFLOW_NAME" "$1"; }

# Nombre de versions AWSCURRENT (0 ou 1) d'un secret, sans jamais lire sa valeur.
# Un secret absent (apply non fait) ou un défaut de droits fait échouer le script.
has_value() {
    local count
    # shellcheck disable=SC2016 # backticks : littéral JMESPath, pas une substitution shell
    count=$(aws secretsmanager list-secret-version-ids --secret-id "$(secret_id "$1")" \
        --query 'length(Versions[?contains(VersionStages, `AWSCURRENT`)])' --output text) \
        || error "secret $(secret_id "$1") illisible : terraform apply de infra/prod fait ?"
    [ "$count" -gt 0 ]
}

existing=0
for name in "${SECRETS[@]}"; do
    if has_value "$name"; then
        existing=$((existing + 1))
    fi
done

if [ "$skip_if_exists" = true ]; then
    if [ "$existing" -eq "${#SECRETS[@]}" ]; then
        echo "Clés JWT déjà présentes dans Secrets Manager : rien à faire."
        exit 0
    fi
    # Une paire incomplète ne peut pas être complétée : la clé publique et la passphrase
    # doivent correspondre à la clé privée
    if [ "$existing" -gt 0 ]; then
        error "$existing secret(s) JWT sur ${#SECRETS[@]} ont une valeur : relancer sans --skip-if-exists pour régénérer la paire complète"
    fi
fi

# Dossier privé, en mémoire (tmpfs) si disponible : les clés n'atteignent pas le disque
umask 077
workdir=$(mktemp -d "$( [ -d /dev/shm ] && [ -w /dev/shm ] && echo /dev/shm || echo "${TMPDIR:-/tmp}")/rateflow-jwt.XXXXXX")
trap 'rm -rf "$workdir"' EXIT

declare -A files=(
    [JWT_PASSPHRASE]="$workdir/passphrase"
    [JWT_SECRET_KEY]="$workdir/private.pem"
    [JWT_PUBLIC_KEY]="$workdir/public.pem"
)

echo "Génération d'une paire RS256 ($KEY_BITS bits) et de sa passphrase"
# 64 caractères hexadécimaux, sans retour à la ligne final (la passphrase est la valeur exacte)
openssl rand -hex 32 | tr -d '\n' > "${files[JWT_PASSPHRASE]}"
openssl genpkey -algorithm RSA -pkeyopt "rsa_keygen_bits:$KEY_BITS" -aes-256-cbc \
    -pass "file:${files[JWT_PASSPHRASE]}" -out "${files[JWT_SECRET_KEY]}" 2> /dev/null
openssl pkey -in "${files[JWT_SECRET_KEY]}" -passin "file:${files[JWT_PASSPHRASE]}" \
    -pubout -out "${files[JWT_PUBLIC_KEY]}"

for name in "${SECRETS[@]}"; do
    # La réponse ne contient que l'ARN, le nom et l'identifiant de version : rien n'est affiché
    aws secretsmanager put-secret-value --secret-id "$(secret_id "$name")" \
        --secret-string "file://${files[$name]}" > /dev/null \
        || error "dépôt de $(secret_id "$name") impossible : paire peut-être incomplète, relancer le script"
    echo "Valeur déposée : $(secret_id "$name")"
done

echo "Clés JWT déposées ; fichiers locaux supprimés."
