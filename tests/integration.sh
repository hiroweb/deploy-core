#!/usr/bin/env bash
set -euo pipefail

export POC_SOURCE
POC_SOURCE=$(mktemp -d)
trap 'rm -rf -- "$POC_SOURCE"' EXIT
git -C "$POC_SOURCE" init -q -b main
git -C "$POC_SOURCE" config user.name Integration
git -C "$POC_SOURCE" config user.email integration@example.invalid
git -C "$POC_SOURCE" config commit.gpgsign false
cd "$POC_SOURCE"
mkdir -p src/{uploads,data,css/deep,deep/one/two} config
cat > build.sh <<'BUILD'
#!/usr/bin/env bash
set -euo pipefail
cp -R src dist
BUILD
chmod +x build.sh
printf old > src/index.php
printf removed > src/old.php
printf local > src/uploads/file
printf local > src/data/file
printf ignored > src/error.log
printf deep > src/deep/one/two/fileA.txt
printf ignored > src/deep/one/two/fileAB.txt
printf ignored > src/deep/one/two/error.log
printf ignored > src/secretA.php
printf open > src/secretAB.php
printf css > "src/css/root file.css"
printf css > "src/css/deep/deep file.css"
printf configuration > config/settings
git add .
git commit -qm old
old=$(git rev-parse HEAD)
git switch -qc feature
printf new > src/index.php
rm src/old.php
printf extra > src/new.php
git add -A
git commit -qm new
new=$(git rev-parse HEAD)
git tag -a release-tag -m 'Test annotated tag'
tag=$(git rev-parse release-tag)
git branch broken
git switch -q broken
printf '\nexit 7\n' >> build.sh
git commit -qam 'broken build'
git switch -q main
git branch unsafe
git switch -q unsafe
ln -s /etc/passwd src/link
git add src/link
git commit -qm 'unsafe symlink'
git switch -qc changed feature
printf changed > config/settings
printf partial > src/index.php
git commit -qam 'changed config and page'
failed_sha=$(git rev-parse HEAD)
git switch -q main
printf dirty > src/index.php
cd "${POC_WORK:-/work}"

fail() {
    if "$@"; then
        echo "Expected failure: $*" >&2
        exit 1
    fi
}
dep() {
    vendor/bin/dep --no-ansi "$@"
}
remote() {
    ssh -F /dev/null -i "$POC_SSH_KEY" -p "$POC_SSH_PORT" \
        -o IdentitiesOnly=yes -o BatchMode=yes -o StrictHostKeyChecking=yes \
        -o "UserKnownHostsFile=$POC_KNOWN_HOSTS" "${POC_SSH_USER:-deploy}@$POC_SSH_HOST" "set -e; ${POC_REMOTE_HOME:+export HOME=$POC_REMOTE_HOME; }$*"
}
state() {
    remote 'set -o pipefail; tar --sort=name --format=gnu -cf - -C "$HOME" sites | sha256sum'
}
confirm() {
    local answer=$1
    shift
    printf '%s\n' "$answer" | dep "$@"
}

if [[ -z ${POC_REMOTE_HOME:-} ]]; then
    remote 'test "$(id -un)" = deploy && ! command -v git && ! command -v composer && ! command -v node'
fi
smoke=$(dep direct:smoke staging) || { printf "%s\n" "$smoke"; exit 1; }
printf "%s\n" "$smoke"
[[ "$smoke" == *local-ok*remote-ok* ]]
remote 'for env in production staging qa customer-a; do
    cd "$HOME/sites/$env/html" || exit
    mkdir uploads data nfs
    ln -s /tmp uploads/link
    printf live > uploads/file
    printf live > data/file
    printf live > nfs/file
    printf retain > retained.txt
    printf stale > stale.php
    printf log > error.log
done'
before=$(state)
dep direct:preview production --plan
[[ $(state) == "$before" ]]
preview=$(dep direct:preview production) || { printf "%s\n" "$preview"; exit 1; }
printf "%s\n" "$preview"
[[ "$preview" == *index.php*stale.php* || "$preview" == *stale.php*index.php* ]]
yaml_preview=$(dep -f tests/yaml-mappings.php direct:preview production) || { printf "%s\n" "$yaml_preview"; exit 1; }
[[ "$yaml_preview" == *index.php* && "$yaml_preview" == *stale.php* && "$yaml_preview" == *settings* ]]
[[ $(state) == "$before" ]]
fail dep direct:apply production --branch=feature
fail dep direct:apply production --commit="$old"
fail dep direct:apply staging --commit="$old"
fail dep direct:apply qa --branch=feature --commit="$old"
fail dep direct:apply qa --commit="$tag"
for invalid in empty parent absolute outside overlap; do
    POC_INVALID_CONFIG=$invalid fail dep -f tests/invalid-config.php direct:preview customer-a
done
fail dep direct:apply staging --branch=release-tag
fail dep direct:apply staging --tag=release-tag
fail dep direct:apply staging --branch=broken
fail dep direct:apply staging --branch=unsafe
fail dep direct:apply 'staging,qa'
fail dep direct:apply production -o direct_policy=broken
fail dep direct:apply -n production
fail dep direct:apply production </dev/null
printf 'deploy production %s' "$old" | fail dep direct:apply production
fail confirm '' direct:apply qa --commit="$old"
fail confirm n direct:apply qa --commit="$old"
fail confirm "deploy production $new" direct:deploy production
fail confirm "deploy qa $old" direct:deploy production
fail confirm "deploy production $old " direct:apply production
[[ $(state) == "$before" ]]

confirm "deploy production $old" direct:apply production
remote 'test "$(cat ~/sites/production/html/index.php)" = old &&
    test "$(cat ~/sites/production/config/settings)" = configuration &&
    test ! -e ~/sites/production/html/stale.php'
dep direct:apply staging --branch=feature
confirm y direct:deploy qa --commit="$new"
dep direct:deploy customer-a
remote 'cd ~/sites
    test "$(cat staging/html/index.php)" = new &&
    test "$(cat qa/html/index.php)" = new &&
    test "$(cat customer-a/html/index.php)" = old &&
    test -e staging/html/stale.php && test -e qa/html/stale.php &&
    test ! -e customer-a/html/stale.php && test -e customer-a/html/retained.txt &&
    test -e "customer-a/html/css/root file.css" &&
    test -e "customer-a/html/css/deep/deep file.css" &&
    test -e customer-a/html/deep/one/two/fileA.txt &&
    test ! -e customer-a/html/deep/one/two/fileAB.txt &&
    test ! -e customer-a/html/secretA.php &&
    test -e customer-a/html/secretAB.php &&
    test -e staging/html/secretA.php &&
    test ! -e customer-a/html/deep/one/two/error.log &&
    test -e staging/html/deep/one/two/fileAB.txt &&
    test ! -e staging/html/deep/one/two/error.log &&
    diff production/config/settings customer-a/config/settings'

# Change the branch after the plan. Only the displayed SHA may be transferred.
git -C "$POC_SOURCE" update-ref refs/heads/main "$new"
(
    for attempt in {1..200}; do
        if [[ -f "$POC_SOURCE/direct-plan.log" ]] && grep -q 'Type exactly:' "$POC_SOURCE/direct-plan.log"; then
            git -C "$POC_SOURCE" update-ref refs/heads/main "$old" "$new"
            printf 'deploy production %s\n' "$new"
            exit 0
        fi
        sleep .1
    done
    exit 1
) | dep direct:deploy production > "$POC_SOURCE/direct-plan.log" 2>&1 &
update_pid=$!
wait "$update_pid" || { cat "$POC_SOURCE/direct-plan.log"; exit 1; }
remote 'cd ~/sites/production/html && test "$(cat index.php)" = new && test -e new.php && test ! -e old.php'

# A writer outside the Recipe changes the destination during approval.
(
    for attempt in {1..200}; do
        if [[ -f "$POC_SOURCE/direct-changed.log" ]] && grep -q 'Type exactly:' "$POC_SOURCE/direct-changed.log"; then
            remote 'printf external > ~/sites/production/html/writer.php'
            printf 'deploy production %s\n' "$old"
            exit 0
        fi
        sleep .1
    done
    exit 1
) | fail dep direct:deploy production > "$POC_SOURCE/direct-changed.log" 2>&1
grep -q 'Destination changed' "$POC_SOURCE/direct-changed.log" || { cat "$POC_SOURCE/direct-changed.log"; exit 1; }
remote 'test "$(cat ~/sites/production/html/index.php)" = new &&
    test "$(cat ~/sites/production/html/writer.php)" = external'

fail dep direct:rollback production --restore="$old"
fail dep direct:rollback staging --restore="$old"
fail dep direct:rollback production --restore="$failed_sha" --restore-delete
confirm "rollback production $old" direct:rollback production --restore="$old" --restore-delete
remote 'cd ~/sites/production
    test "$(cat html/index.php)" = old && test -e html/old.php && test ! -e html/new.php &&
    grep -q " rollback-complete " .direct-history'
remote 'printf drift > ~/sites/qa/html/index.php'
confirm y direct:rollback qa --restore="$new"
remote 'cd ~/sites/qa &&
    test "$(cat html/index.php)" = new && test -e html/stale.php &&
    grep -q " rollback-overlay " .direct-history'
remote 'for env in production staging qa customer-a; do
    cd "$HOME/sites/$env/html" || exit
    for file in uploads/file data/file nfs/file; do
        test "$(cat "$file")" = live || exit 1
    done
    test "$(cat error.log)" = log && test "$(readlink uploads/link)" = /tmp || exit 1
done'

dep -f tests/yaml-mappings.php direct:apply qa
remote 'cd ~/sites/qa/html && test -e old.php && test -e new.php &&
    test -e stale.php && test "$(cat index.php)" = new'

# An existing lock, unsafe remote symlink and failed transfer must never record success.
remote 'mkdir ~/.direct-locks/staging'
fail dep direct:apply staging
remote 'rmdir ~/.direct-locks/staging && ln -s /tmp ~/sites/staging/html/outside'
fail dep direct:apply staging
remote 'rm ~/sites/staging/html/outside &&
    cd ~/sites/staging/config &&
    mv settings settings-live &&
    mkdir settings &&
    mv settings-live settings/retained'
fail dep direct:apply staging --branch=changed
remote "test \"\$(cat ~/sites/staging/html/index.php)\" = partial &&
    test \"\$(cat ~/sites/staging/config/settings/retained)\" = configuration &&
    test ! -e ~/.direct-locks/staging &&
    grep -q ' partial-or-unknown $failed_sha ' ~/sites/staging/.direct-history &&
    ! grep -q ' success $failed_sha ' ~/sites/staging/.direct-history"

dep -f tests/standard-release.php comparison:release staging
dep -f tests/standard-release.php comparison:release staging
remote 'cd ~/release-comparison &&
    test "$(readlink current)" = releases/2 &&
    test -f releases/1/settings && test -f current/settings &&
    test -d shared && test -f .dep/releases_log'
echo 'Deployer PoC SSH/rsync integration passed'
