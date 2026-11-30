#!/bin/sh
# Taille non compressée d'une image, en octets : somme des tailles de ses couches.
# Utilisé par « make prod-size » et le job CI « image ».
#
# Pourquoi pas « docker image inspect -f '{{.Size}}' » seul : avec le stockage d'images
# containerd (Docker Desktop, et défaut des nouvelles installations depuis Docker 29),
# cette valeur additionne les couches décompressées ET les blobs compressés, donc
# surestime la taille réelle d'environ 30 %. La somme des couches donne la même
# mesure quel que soit le stockage ; « docker image inspect » sert à vérifier l'image.
set -eu

image="${1:?usage: image-size.sh IMAGE}"
docker image inspect "$image" >/dev/null
docker history --human=false --format '{{.Size}}' "$image" | awk '{ s += $1 } END { printf "%d\n", s }'
