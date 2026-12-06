#!/usr/bin/env bash
set -euo pipefail

core=$(cd "$(dirname "$0")/.." && pwd)
scratch=$(mktemp -d)
trap 'rm -rf -- "$scratch"' EXIT
export XDG_STATE_HOME="$scratch/state" GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=protocol.file.allow GIT_CONFIG_VALUE_0=always
export GIT_AUTHOR_NAME=Integration GIT_AUTHOR_EMAIL=integration@example.invalid
export GIT_COMMITTER_NAME=$GIT_AUTHOR_NAME GIT_COMMITTER_EMAIL=$GIT_AUTHOR_EMAIL
remote_base=${POC_REMOTE_BASE:-/home/deploy/project-sites}
user=${POC_SSH_USER:-deploy}
ssh_config="$scratch/ssh_config"
cat > "$ssh_config" <<CONFIG
Host test-server
  HostName $POC_SSH_HOST
  Port $POC_SSH_PORT
  User $user
  IdentityFile $POC_SSH_KEY
  UserKnownHostsFile $POC_KNOWN_HOSTS
  StrictHostKeyChecking yes
  BatchMode yes
  IdentitiesOnly yes
CONFIG
remote() { ssh -F "$ssh_config" test-server "set -eu; cd '$remote_base'; $1"; }
reject() {
    if "$@"; then
        printf 'Expected failure: %s\n' "$*" >&2
        exit 1
    fi
}
check_root_warning() {
    local warning='WARNING: Remote SSH commands run as root.'
    if [[ $user == root ]]; then
        [[ $1 == *"$warning"* ]]
    else
        [[ $1 != *"$warning"* ]]
    fi
}

mkdir "$scratch/bin" "$scratch/core" "$scratch/content" "$scratch/project"
cp "$core/bin/dp" "$scratch/bin/dp"
export PATH="$scratch/bin:$PATH"
cp -r "$core/bin" "$core/recipe" "$core/composer.json" "$core/composer.lock" "$core/.gitignore" "$scratch/core/"
git -C "$scratch/core" init -qb main
git -C "$scratch/core" add .
git -C "$scratch/core" commit -qm first
core_v1=$(git -C "$scratch/core" rev-parse HEAD)
git -C "$scratch/core" commit --allow-empty -qm second
core_v2=$(git -C "$scratch/core" rev-parse HEAD)
git -C "$scratch/content" init -qb main
printf 'pinned\n' > "$scratch/content/content.txt"
git -C "$scratch/content" add .
git -C "$scratch/content" commit -qm content
content_pin=$(git -C "$scratch/content" rev-parse HEAD)

remote 'for dir in production/theme production/plugins staging/theme staging/plugins vendor/plugins child/theme child/parent static/site static/dependency; do mkdir -p "$dir"; done
    mkdir -p production/theme/uploads production/theme/customer-media static/site/deploy-core
    echo live > production/theme/uploads/file
    echo asset > production/theme/customer-media/file
    mkdir -p production/theme/server-state
    ln -s /tmp production/theme/server-state/link
    echo theme-live > production/theme/server-state/sentinel
    echo secret > production/theme/.env.local
    echo db > production/theme/live.sql
    echo old-plugin > production/plugins/unmanaged.php
    echo parent > child/parent/style.css
    echo retained > static/site/deploy-core/keep.txt
    echo stale > static/site/stale.txt'

cd "$scratch/project"
git init -qb main
git submodule add -q "$scratch/core" deploy-core
git -C deploy-core checkout -q "$core_v1"
module_url="$scratch/content"
origin_url="$scratch/origin.git"
if [[ ${POC_GIT_SSH:-0} == 1 ]]; then
    # The loopback fixture exposes the same disposable directory over authenticated SSH.
    export GIT_SSH_COMMAND="ssh -F '$ssh_config'"
    module_url="ssh://test-server$scratch/content"
    origin_url="ssh://test-server$scratch/origin.git"
fi
git submodule add -q "$module_url" modules/content
printf 'later\n' > "$scratch/content/content.txt"
git -C "$scratch/content" commit -qam later
git -C modules/content pull -q --ff-only
# The staged gitlink still references the first content commit.
[[ $(git -C modules/content rev-parse HEAD) != "$content_pin" ]]
mkdir -p theme/uploads theme/customer-media theme/server-state plugins child-theme static
printf '<?php echo "first";\n' > theme/index.php
printf '<?php echo "removed";\n' > theme/old.php
printf 'fixture\n' > theme/uploads/file
printf 'fixture\n' > theme/customer-media/file
printf 'fixture\n' > theme/server-state/sentinel
printf 'fixture\n' > theme/.env.local
printf 'fixture\n' > theme/live.sql
printf '<?php // plugin\n' > plugins/plugin.php
printf '<?php // child\n' > child-theme/functions.php
printf 'hello\n' > static/index.html
mkdir static/deploy-core
printf 'blocked\n' > static/deploy-core/internal.txt
cp "$core"/tests/fixtures/vite/{package.json,package-lock.json,build.cjs,entry.js} .
cat > deploy.yaml <<YAML
protect: [customer-media]
protect_paths: [theme/server-state]
php_lint: local
submodules: [modules/content]
check: 'test -f package-lock.json'
mappings:
  theme: {source: theme, destination: '{{root}}/theme', delete: true}
  plugins: {source: plugins, destination: '{{root}}/plugins', delete: false}
  dependency: {source: modules/content, destination: '{{root}}/dependency', enabled: false}
environments:
  production:
    ssh: &ssh {host: test-server, config_file: '$ssh_config'}
    root: $remote_base/production
    delete: true
    rollback: true
    confirmation: phrase
    build: 'test -f package-lock.json && npm ci --prefer-offline --no-audit --no-fund && npm run build -- theme/dist && test -s theme/dist/manifest.json'
  staging:
    ssh: *ssh
    root: $remote_base/staging
    allow_branch: true
    allow_commit: true
    commit_scope: all
    confirmation: 'yes'
  vendor:
    ssh: *ssh
    root: $remote_base/vendor
    submodules: []
    mappings:
      theme: {enabled: false}
  child:
    ssh: *ssh
    root: $remote_base/child
    delete: true
    mappings:
      theme: {source: child-theme}
      plugins: {enabled: false}
  static:
    ssh: *ssh
    root: $remote_base/static
    mappings:
      dependency: {enabled: true}
      theme: {source: static, destination: '{{root}}/site', delete: true}
      plugins: {enabled: false}
YAML
git add build.cjs entry.js package.json package-lock.json theme plugins child-theme static deploy.yaml deploy-core
git commit -qm first
first=$(git rev-parse HEAD)
git init -q --bare -b main "$scratch/origin.git"
git remote add origin "$origin_url"
git push -q origin main

# Launcher and fixed-version behavior across independent project worktrees.
dp --help >/dev/null
reject dp --version
cp -r "$core/vendor" deploy-core/vendor
[[ $(dp --version) == *"$core_v1"*8.0.5* ]]
reject dp production --plan
reject dp production apply -o
reject dp '*prod' apply
reject dp apply production
reject dp history production --commit="$first"
reject dp rollback production
git clone -q "$scratch/origin.git" "$scratch/other"
reject bash -c 'cd "$1"; dp --version' _ "$scratch/other"
git -C "$scratch/other" submodule update -q --init deploy-core
cp -r "$core/vendor" "$scratch/other/deploy-core/vendor"
git -C "$scratch/other/deploy-core" checkout -q "$core_v2"
reject bash -c 'cd "$1"; dp --version' _ "$scratch/other"
git -C "$scratch/other" add deploy-core
git -C "$scratch/other" commit -qm update
[[ $(cd "$scratch/other"; dp --version) == *"$core_v2"* ]]
[[ $(cd theme; dp --version) == *"$core_v1"* ]]
[[ $(cd "$scratch"; "$scratch/project/deploy-core/bin/dp" --version) == *"$core_v1"* ]]
git -C "$scratch/other" revert --no-edit HEAD >/dev/null
git -C "$scratch/other" submodule update -q --init deploy-core
[[ $(cd "$scratch/other"; dp --version) == *"$core_v1"* ]]
mv deploy.yaml config.saved
reject dp production dry-run
mv config.saved deploy.yaml
cp deploy.yaml config.saved
printf '\nunknown: true\n' >> deploy.yaml
reject dp production dry-run
mv config.saved deploy.yaml
cp deploy.yaml config.saved
sed -i "s@destination: '{{root}}/plugins'@destination: '{{root}}/theme/overlap'@" deploy.yaml
reject dp history production
mv config.saved deploy.yaml

before=$(remote 'tar --sort=name -cf - . | sha256sum')
preview=$(dp production dry-run) || { printf "%s\n" "$preview"; exit 1; }
check_root_warning "$preview"
[[ $preview == *"Changes:"* && $preview == *"PHP CHECK:"* && $preview == *index.php* ]]
[[ $(remote 'tar --sort=name -cf - . | sha256sum') == "$before" ]]
reject dp production apply --branch=main
reject bash -c 'printf "y\n" | dp production apply'
remote 'test ! -e production/theme/index.php
    test ! -e production/.direct-history; test ! -e production/.direct-lock'

applied=$(printf 'deploy production %s\n' "$first" | dp production apply) ||
    { printf '%s\n' "$applied"; exit 1; }
check_root_warning "$applied"
remote 'grep -q first production/theme/index.php
    test -s production/theme/dist/manifest.json
    grep -q pinned production/theme/dist/assets/*.js
    test "$(cat production/theme/uploads/file)" = live
    test "$(cat production/theme/customer-media/file)" = asset
    test "$(cat production/theme/server-state/sentinel)" = theme-live
    test -L production/theme/server-state/link
    test "$(cat production/theme/.env.local)" = secret
    test "$(cat production/theme/live.sql)" = db
    test -f production/plugins/unmanaged.php'
first_history=$(dp history production)
check_root_warning "$first_history"
[[ $first_history == *"success $first"* ]]

printf '<?php echo "second";\n' > theme/index.php
git rm -q theme/old.php
git add theme/index.php
git commit -qm second
second=$(git rev-parse HEAD)
git push -q origin main
printf '<?php echo "dirty";\n' > theme/index.php
printf 'deploy production %s\n' "$second" | dp production apply
remote 'grep -q second production/theme/index.php; test ! -e production/theme/old.php'
reject dp rollback production --commit="$first"
rolled_back=$(printf 'rollback production %s\n' "$first" | dp rollback production --commit="$first" --restore-delete) ||
    { printf '%s\n' "$rolled_back"; exit 1; }
check_root_warning "$rolled_back"
remote 'grep -q first production/theme/index.php; test -f production/theme/old.php; test -f production/plugins/unmanaged.php'
dp history production | grep "rollback-overlay $first" >/dev/null

git switch -qc feature/broken
printf '<?php function (\n' > theme/index.php
git add theme/index.php
git commit -qm 'bad syntax'
bad=$(git rev-parse HEAD)
reject dp staging dry-run --commit="$bad"
git push -q origin HEAD
git push -q origin "$second:refs/heads/feature/published"
reject dp production dry-run --commit="$bad"
reject dp staging apply --branch=feature/broken
remote 'test ! -e staging/theme/index.php; test ! -e staging/.direct-history; test ! -e staging/.direct-lock'
printf 'YES\n' | dp staging apply --branch=feature/published
dp staging dry-run --commit="$second"
remote 'grep -q second staging/theme/index.php'

# The preflight fails before rsync when origin cannot provide a requested module.
mv "$scratch/content" "$scratch/missing-content"
reject dp staging dry-run --commit="$second"
mv "$scratch/missing-content" "$scratch/content"
cp deploy.yaml config.saved
sed -i 's/.*npm ci --prefer-offline --no-audit --no-fund.*theme\/dist.*/    build: "exit 7"/' deploy.yaml
reject dp production apply
mv config.saved deploy.yaml
remote 'grep -q first production/theme/index.php; test ! -e production/.direct-lock'

dp vendor apply
dp child apply
remote 'test -f vendor/plugins/plugin.php
    test -f child/theme/functions.php; test ! -e child/theme/dist
    test "$(cat child/parent/style.css)" = parent'
cp deploy.yaml config.saved
sed -i '/root: .*\/child$/a\    build: "npm ci --prefer-offline --no-audit --no-fund \&\& npm run build -- child-theme/dist"' deploy.yaml
dp child apply
mv config.saved deploy.yaml
dp static apply
remote 'test -s child/theme/dist/manifest.json
    grep -q pinned child/theme/dist/assets/*.js
    test "$(cat child/parent/style.css)" = parent
    grep -q hello static/site/index.html
    test -f static/site/stale.txt
    test ! -e static/site/deploy-core/internal.txt
    test "$(cat static/dependency/content.txt)" = pinned
    test ! -e static/dependency/.git
    test "$(cat static/site/deploy-core/keep.txt)" = retained'
# On a host with Docker, exercise the real Docker PHP lint backend, not a stub.
if [[ ${POC_DOCKER_PHP_LINT:-0} == 1 ]]; then
    cp deploy.yaml config.saved
    sed -i 's/^php_lint: local$/php_lint: php:8.3-cli-bookworm/' deploy.yaml
    before=$(remote 'tar --sort=name -cf - staging/theme staging/plugins staging/.direct-history | sha256sum')
    # main's first commit contains PHP different from the deployed second commit.
    preview=$(dp staging dry-run --commit="$first") || { printf '%s\n' "$preview"; exit 1; }
    [[ $preview == *"PHP CHECK:"* && $preview == *"/workspace/theme/index.php"* && $preview == *"No syntax errors detected"* ]]
    [[ $(remote 'tar --sort=name -cf - staging/theme staging/plugins staging/.direct-history | sha256sum') == "$before" ]]
    # Supply a valid confirmation so a missing lint check cannot pass this test.
    if output=$(printf 'yes\n' | dp staging apply --branch=feature/broken 2>&1); then
        printf '%s\n' "$output" >&2
        echo 'Docker PHP lint failed to block invalid PHP' >&2
        exit 1
    fi
    printf '%s\n' "$output"
    [[ $output == *"PHP CHECK:"* && $output == *"/workspace/theme/index.php"* && $output == *"Parse error"* ]]
    [[ $(remote 'tar --sort=name -cf - staging/theme staging/plugins staging/.direct-history | sha256sum') == "$before" ]]
    remote 'test ! -e staging/.direct-lock'
    mv config.saved deploy.yaml
    echo 'Docker PHP lint integration passed'
fi
echo 'dp project SSH/rsync integration passed'

# Use the documented Laravel mapping through the same project CLI and SSH host.
git switch -q main
cp -r "$core/tests/fixtures/laravel" src
mkdir -p src/bootstrap/cache src/database src/public/.well-known src/storage src/tests src/data src/app/example/data
printf 'from-build\n' > src/bootstrap/cache/sentinel
printf 'from-git\n' > src/.env
printf 'from-git\n' > src/database/database.sqlite
printf 'from-git\n' > src/public/.well-known/challenge
printf 'from-git\n' > src/storage/sentinel
printf 'from-git\n' > src/data/sentinel
printf 'app-data\n' > src/app/example/data/payload
printf 'from-git\n' > src/app/example/private.key
printf 'unmanaged\n' > src/tests/should-not-deploy.php
printf 'retain-outside-delete-paths\n' > src/public/old.txt
sed -e "s|ssh: .*|ssh: {host: test-server, config_file: '$ssh_config'}|" \
    -e "s|root: .*|root: $remote_base/laravel|" \
    -e '/^protect_paths:/a\  - vendor/private-cache' "$core/examples/deploy.laravel.yaml" > deploy.yaml
git add src deploy.yaml
git commit -qm 'Laravel fixture'
laravel_first=$(git rev-parse HEAD)
git push -q origin main

remote 'mkdir -p laravel/{public/.well-known,database,data,storage,bootstrap,vendor/private-cache,app/example} laravel-cache
    cd laravel
    mkdir -p storage/framework/{views,sessions,cache/data} storage/logs storage/app/public
    ln -s ../../laravel-cache bootstrap/cache
    ln -s ../storage/app/public public/storage
    printf "APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=\nAPP_DEBUG=true\nSESSION_DRIVER=array\n" > .env
    printf live > storage/sentinel
    printf live > database/database.sqlite
    printf live > data/sentinel
    printf live > vendor/private-cache/sentinel
    printf live > app/example/private.key
    printf "<?php return [];\n" > bootstrap/cache/events.php
    printf live > bootstrap/cache/sentinel
    printf live > public/.well-known/challenge'

cp deploy.yaml config.saved
sed -i '/^    include:/,/^    delete_paths:/{ /^    delete_paths:/!d; }' deploy.yaml
reject dp history production
cp config.saved deploy.yaml
sed -i '/^    delete_paths:/d' deploy.yaml
reject dp history production
cp config.saved deploy.yaml
sed -i '/^environments:/i\  overlap: {source: src, destination: "{{root}}/public"}' deploy.yaml
reject dp history production
mv config.saved deploy.yaml

laravel_state() { remote 'set -o pipefail; tar --sort=name -cf - laravel laravel-cache | sha256sum'; }
laravel_http() {
    remote 'cd laravel
        log=$(mktemp)
        php -S 127.0.0.1:18373 -t public > "$log" 2>&1 &
        server_pid=$!
        trap '\''result=$?; kill "$server_pid" 2>/dev/null || true; wait "$server_pid" 2>/dev/null || true; if (( result != 0 )); then cat "$log" >&2; fi; rm -f "$log"'\'' EXIT
        curl -fs --retry 10 --retry-connrefused --retry-delay 1 http://127.0.0.1:18373/up >/dev/null
        page=$(curl -fsS http://127.0.0.1:18373/)
        asset=$(printf "%s\n" "$page" | sed -n '\''s|.*http://127.0.0.1:18373\(/build/assets/[^"]*\.js\).*|\1|p'\'')
        test -n "$asset"
        curl -fsS "http://127.0.0.1:18373$asset" | grep -q loaded
        printf "%s\n" "$page"'
}
before=$(laravel_state)
preview=$(dp production dry-run --commit="$laravel_first") || { printf '%s\n' "$preview"; exit 1; }
[[ $preview == *artisan* && $preview == *composer.lock* && $preview == *manifest.json* ]]
[[ $preview == *'|vendor/symfony/string/Resources/data/wcswidth_table_wide.php'* ]]
[[ $preview != *'|data/sentinel'* && $preview != *'|app/example/private.key'* ]]
[[ $(laravel_state) == "$before" ]]
printf 'deploy production %s\n' "$laravel_first" | dp production apply --commit="$laravel_first" > "$scratch/laravel-apply.log" ||
    { tail -100 "$scratch/laravel-apply.log"; exit 1; }
page=$(laravel_http) || { printf '%s\n' "$page"; exit 1; }
[[ $page == *'<body>first</body>'* ]] || { printf '%s\n' "$page"; exit 1; }
remote 'cd laravel
    test "$(cat vendor/deploy-fixture/runtime-fixture/data/info.txt)" = runtime-v1
    test "$(cat vendor/deploy-fixture/legacy-fixture/data/info.txt)" = legacy-v1
    test ! -e bootstrap/cache/events.php
    test -f bootstrap/cache/packages.php
    find public/build/assets -name "*.js" -printf "%f\n"' > "$scratch/first-assets"

# Update one dependency, remove another and add a third using local dist fixtures.
sed -i 's/"version": "1.0.0"/"version": "2.0.0"/' src/packages/runtime/composer.json
printf 'runtime-v2\n' > src/packages/runtime/data/info.txt
cp -r src/packages/legacy src/packages/added
sed -i 's/legacy-fixture/added-fixture/' src/packages/added/composer.json
printf 'added-v1\n' > src/packages/added/data/info.txt
sed -i 's/legacy-fixture/added-fixture/' src/composer.json
COMPOSER_DISABLE_NETWORK=1 composer update 'deploy-fixture/*' --working-dir=src \
    --no-install --no-interaction --no-scripts --no-audit
printf 'document.documentElement.dataset.asset = "loaded-v2";\n' > src/resources/app.js
sed -i "s/'first'/'second'/" src/routes/web.php
git rm -q src/public/old.txt
git add src
git commit -qm 'Laravel update'
laravel_second=$(git rev-parse HEAD)
git push -q origin main
printf 'deploy production %s\n' "$laravel_second" | dp production apply --commit="$laravel_second" > "$scratch/laravel-apply.log" ||
    { tail -100 "$scratch/laravel-apply.log"; exit 1; }
page=$(laravel_http) || { printf '%s\n' "$page"; exit 1; }
[[ $page == *'<body>second</body>'* ]] || { printf '%s\n' "$page"; exit 1; }
dp history production | grep "success $laravel_first" >/dev/null
dp history production | grep "success $laravel_second" >/dev/null
remote 'cd laravel
    test -x artisan; test -s composer.json; test -s vendor/autoload.php
    test -s public/build/manifest.json; test -f public/old.txt
    test ! -e tests/should-not-deploy.php; test ! -e node_modules
    grep -q "^SESSION_DRIVER=array$" .env
    test "$(cat database/database.sqlite)" = live
    test "$(cat storage/sentinel)" = live
    test "$(cat data/sentinel)" = live
    test "$(cat app/example/data/payload)" = app-data
    test "$(cat app/example/private.key)" = live
    test "$(cat vendor/private-cache/sentinel)" = live
    test "$(cat vendor/deploy-fixture/runtime-fixture/data/info.txt)" = runtime-v2
    test "$(cat vendor/deploy-fixture/added-fixture/data/info.txt)" = added-v1
    test ! -e vendor/deploy-fixture/legacy-fixture
    if grep -q "deploy-fixture/legacy-fixture" vendor/composer/installed.php; then exit 1; fi
    grep -q "deploy-fixture/added-fixture" vendor/composer/installed.php
    test "$(cat bootstrap/cache/sentinel)" = live
    test "$(cat public/.well-known/challenge)" = live
    test "$(readlink bootstrap/cache)" = ../../laravel-cache
    test "$(readlink public/storage)" = ../storage/app/public
    test ! -e .direct-lock'
while IFS= read -r asset; do
    remote "test ! -e 'laravel/public/build/assets/$asset'"
done < "$scratch/first-assets"

git commit --allow-empty -qm 'Post-deploy failure fixture'
failed_post=$(git rev-parse HEAD)
git push -q origin main
cp deploy.yaml config.saved
sed -i '/^post_deploy:/a\  printf "post-deploy hook failed\\n"; exit 7' deploy.yaml
if output=$(printf 'deploy production %s\n' "$failed_post" | dp production apply --commit="$failed_post" 2>&1); then
    echo 'Post-deploy failure should block success' >&2
    exit 1
fi
[[ $output == *'post-deploy hook failed'* ]] || { printf '%s\n' "$output"; exit 1; }
mv config.saved deploy.yaml
history=$(dp history production)
[[ $history == *"partial-or-unknown $failed_post"* && $history != *"success $failed_post"* ]]
remote 'test ! -e laravel/.direct-lock'

printf 'rollback production %s\n' "$laravel_first" | dp rollback production --commit="$laravel_first" --restore-delete > "$scratch/laravel-apply.log" ||
    { tail -100 "$scratch/laravel-apply.log"; exit 1; }
page=$(laravel_http) || { printf '%s\n' "$page"; exit 1; }
[[ $page == *'<body>first</body>'* ]] || { printf '%s\n' "$page"; exit 1; }
remote 'cd laravel
    test "$(cat vendor/deploy-fixture/runtime-fixture/data/info.txt)" = runtime-v1
    test "$(cat vendor/deploy-fixture/legacy-fixture/data/info.txt)" = legacy-v1
    test ! -e vendor/deploy-fixture/added-fixture
    if grep -q "deploy-fixture/added-fixture" vendor/composer/installed.php; then exit 1; fi
    test "$(cat vendor/private-cache/sentinel)" = live'
dp history production | grep "rollback-overlay $laravel_first" >/dev/null

before=$(laravel_state)
rm src/package-lock.json
git add -u src/package-lock.json
git commit -qm 'Break the Vite build'
broken_build=$(git rev-parse HEAD)
git push -q origin main
if output=$(printf 'deploy production %s\n' "$broken_build" | dp production apply --commit="$broken_build" 2>&1); then
    echo 'Missing package-lock.json should stop the Laravel build' >&2
    exit 1
fi
[[ $output == *EUSAGE* && $output == *package-lock.json* ]] || { printf '%s\n' "$output"; exit 1; }
[[ $(laravel_state) == "$before" ]]
echo 'Laravel Composer/Vite, project SSH/rsync and HTTP integration passed'
