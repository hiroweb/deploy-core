#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."
export POC_TEST_DIR
POC_TEST_DIR=$(mktemp -d)
project="deploy-poc-${POC_TEST_DIR##*.}"
project=${project,,}
compose=(docker compose --project-name "$project")
cleanup() {
    local status=$?
    if (( status != 0 )); then
        "${compose[@]}" logs server >&2 || true
    fi
    "${compose[@]}" down --volumes --remove-orphans --rmi local || true
    rm -rf -- "$POC_TEST_DIR"
}
trap cleanup EXIT

mkdir "$POC_TEST_DIR/source"
cp .gitignore composer.json composer.lock deploy.php "$POC_TEST_DIR/source/"
cp -r bin examples recipe tests "$POC_TEST_DIR/source/"

ssh-keygen -q -t ed25519 -N '' -f "$POC_TEST_DIR/id_ed25519"
"${compose[@]}" build server controller
"${compose[@]}" up -d --no-build server
host_key=''
for attempt in {1..30}; do
    if host_key=$("${compose[@]}" exec -T server cat /etc/ssh/ssh_host_ed25519_key.pub 2>/dev/null); then
        break
    fi
    sleep 1
done
[[ "$host_key" == ssh-ed25519\ * ]]
printf 'server %s\n' "$host_key" > "$POC_TEST_DIR/known_hosts"
"${compose[@]}" run --rm -T --no-deps controller bash -euo pipefail -c '
    cp /source/.gitignore /source/composer.{json,lock} /source/deploy.php .
    cp -r /source/bin /source/examples /source/recipe /source/tests .
    composer validate
    composer install --no-interaction --prefer-dist --no-progress
    find deploy.php recipe tests -name "*.php" -print0 | xargs -0 -n1 php -l
    bash tests/integration.sh
    bash tests/project.sh
    POC_SSH_USER=root POC_REMOTE_BASE=/srv/root-project-sites bash tests/project.sh
'
