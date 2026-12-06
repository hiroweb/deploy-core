<?php

declare(strict_types=1);

namespace Deployer;

use RuntimeException;

function directOrigin(string $temporary, array $policy, bool $rollback): string
{
    // Resolve relative local URLs before switching to the isolated repository.
    $origin = directGit('remote get-url origin');
    if (!str_contains($origin, ':') && !str_starts_with($origin, '/')) {
        $origin = get('direct_repository') . '/' . $origin;
    }
    $path = "$temporary/origin";
    runLocally('git init -q ' . quote($path));
    set('direct_repository', $path);
    directGit('remote add -- origin ' . quote($origin));

    [$branch, $commit] = directSelection($policy, $rollback);
    directGit('check-ref-format ' . quote("refs/heads/$branch"));
    $ref = "refs/remotes/origin/$branch";
    $head = "refs/heads/$branch";
    $allBranches = $commit !== null && $policy['commit_scope'] === 'all';
    $advertised = $allBranches ? null : directGit('ls-remote --exit-code origin ' . quote($head));
    $refspec = $allBranches ? '+refs/heads/*:refs/remotes/origin/*' : "+$head:$ref";
    directGit('fetch --no-tags --no-recurse-submodules origin ' . quote($refspec));
    if (!$allBranches && $advertised !== directGit('rev-parse --verify ' . quote($ref)) . "\t$head") {
        throw new RuntimeException('Origin branch moved during fetch; retry');
    }

    if ($commit === null) {
        return directGit('rev-parse --verify ' . quote("$ref^{commit}"));
    }
    directCommit($commit);
    $scope = $allBranches ? 'refs/remotes/origin/' : $ref;
    $reachable = directGit('for-each-ref --format="%(refname)" --contains ' . quote($commit) . ' ' . quote($scope));
    if ($reachable === '' || (!$allBranches && !in_array($ref, explode("\n", $reachable), true))) {
        throw new RuntimeException('Commit is not reachable from an allowed origin branch');
    }

    return $commit;
}

function directExtract(string $temporary, string $work, string $sha, array $modules): void
{
    directGit('archive --format=tar --output=' . quote("$temporary/source.tar") . ' ' . quote($sha));
    runLocally('tar -xf ' . quote("$temporary/source.tar") . ' -C ' . quote($work));
    if (!$modules) {
        return;
    }

    $repository = get('direct_repository');
    directGit('checkout --quiet --detach ' . quote($sha));
    foreach ($modules as $module) {
        $entry = directGit('ls-tree ' . quote($sha) . ' -- ' . quote($module));
        if (!preg_match('/^160000 commit ([0-9a-f]{40})\t' . preg_quote($module, '/') . '$/D', $entry, $match)) {
            throw new RuntimeException("No recorded gitlink at $module");
        }
        directGit('submodule update --init --recursive --checkout -- ' . quote($module));
        $source = "$repository/$module";
        if (trim(runLocally('git -C ' . quote($source) . ' rev-parse HEAD')) !== $match[1]) {
            throw new RuntimeException("Submodule SHA mismatch: $module");
        }
        runLocally('set -o pipefail; mkdir -p -- ' . quote("$work/$module")
            . ' && tar --exclude=.git -cf - -C ' . quote($source) . ' . | tar -xf - -C ' . quote("$work/$module"));
    }
}
