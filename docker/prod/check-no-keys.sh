#!/usr/bin/env bash
# Échoue si l'image contient un fichier de clé ou une clé privée (RFL-44, ADR 0018) : les clés
# JWT de production arrivent à l'exécution par variables d'environnement, jamais dans l'image.
#   docker/prod/check-no-keys.sh rateflow-app:prod [rateflow-web:prod ...]
#
# Le système de fichiers de chaque image est exporté (docker export) et analysé ici, sans exécuter
# l'image ni dépendre de ses outils. Deux contrôles :
#   - aucun fichier .pem, .key, .p12 ou .pfx, hors magasins de certificats publics du système ;
#   - aucune clé privée PEM : un en-tête « -----BEGIN … PRIVATE KEY----- » suivi de son contenu
#     (le binaire PHP contient l'en-tête seul, en constante : ce n'est pas une clé).
# Seuls les chemins fautifs sont affichés, jamais le contenu.
set -euo pipefail

[ $# -ge 1 ] || { echo "Usage : $0 IMAGE [IMAGE...]" >&2; exit 2; }

# Certificats d'autorités publiques (paquet ca-certificates) : aucune clé privée
CA_DIRS=(etc/ssl/certs usr/share/ca-certificates etc/ca-certificates)
PRIVATE_KEY_PATTERN='-----BEGIN[A-Z ]*PRIVATE KEY-----\r?\n(Proc-Type:|[A-Za-z0-9+/=]{16,})'

workdir=$(mktemp -d)
container=
# shellcheck disable=SC2329 # appelée par trap
cleanup() {
    if [ -n "$container" ]; then docker rm "$container" > /dev/null; fi
    chmod -R u+rwX "$workdir" 2> /dev/null || true
    rm -rf "$workdir"
}
trap cleanup EXIT

failed=0
for image in "$@"; do
    rootfs="$workdir/$(tr -c 'a-zA-Z0-9\n' '_' <<< "$image")"
    mkdir -p "$rootfs"
    container=$(docker create "$image")
    # dev/ : nœuds de périphériques, non extractibles sans être root
    docker export "$container" | tar -x -C "$rootfs" --exclude='dev/*'
    docker rm "$container" > /dev/null
    container=
    chmod -R u+rX "$rootfs"

    prune=()
    for dir in "${CA_DIRS[@]}"; do prune+=(-path "$rootfs/$dir" -prune -o); done
    key_files=$(find "$rootfs" "${prune[@]}" -type f \
        \( -iname '*.pem' -o -iname '*.key' -o -iname '*.p12' -o -iname '*.pfx' \) -print)
    # -z : un fichier texte est lu d'un bloc, l'en-tête et la ligne suivante sont comparés ensemble
    private_keys=$(grep -rlzP -- "$PRIVATE_KEY_PATTERN" "$rootfs" || [ $? -eq 1 ])

    if [ -n "$key_files$private_keys" ]; then
        failed=1
        echo "::error::$image contient des clés :"
        printf '%s\n' "$key_files" "$private_keys" | sed "/^$/d; s|^$rootfs||" | sort -u
    else
        echo "$image : aucun fichier de clé ni clé privée"
    fi
done

exit "$failed"
