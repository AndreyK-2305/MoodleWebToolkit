#!/usr/bin/env bash
set -euo pipefail
root=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
cd "$root"
[[ $# == 2 && $1 =~ ^[a-z][a-z0-9_-]{0,63}\.zip$ && $2 =~ ^[0-9a-f]{64}$ ]] || exit 50
export ASSISTANT_PROJECT_ROOT="$root" ASSISTANT_UID="$(id -u)" ASSISTANT_GID="$(id -g)"
export DOCKER_SOCKET_PATH=/var/run/docker.sock DOCKER_GID="$(stat -c %g /var/run/docker.sock)"
export COMPOSE_PROJECT_NAME=moodle-consolidation-production
set -a
. ./.env
set +a
export MOODLE_MANAGED_CONFIG_DIR="${MOODLE_MANAGED_CONFIG_DIR:-$root/managed-config}"
mkdir -p reports
exec {lock}>reports/assistant-run.lock
flock -n "$lock" || { echo ASSISTANT_RUNNING >&2; exit 61; }
docker compose --project-name moodle-consolidation-production run --rm --no-deps -T assistant-runtime \
    pwsh -NoLogo -NoProfile -File scripts/import-source-packages.ps1 -StageZip "$1" -StageSha "$2"
