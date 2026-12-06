<?php

declare(strict_types=1);

namespace Deployer;

use RuntimeException;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;

require __DIR__ . '/origin.php';

const DIRECT_PROTECTED = [
    'uploads', 'data', 'nfs', '.git*', '.env*', '.direct-history', '.direct-lock',
    'deploy-core', 'deploy.yaml', 'node_modules', 'wp-config.php', '*.sql', '*.sql.gz',
    '*.pem', '*.key', 'authorized_keys', '.ssh',
];

function directProtected(): array
{
    $defaults = get('direct_data_scope', 'basename') === 'root'
        ? array_diff(DIRECT_PROTECTED, ['data'])
        : DIRECT_PROTECTED;
    return array_merge($defaults, get('direct_protected', []));
}

function directIsProtected(string $path): bool
{
    foreach (explode('/', $path) as $part) {
        foreach (directProtected() as $pattern) {
            if (fnmatch($pattern, $part)) {
                return true;
            }
        }
    }
    return false;
}

// Deployer proxies questions to the master. Keep whitespace significant for these prompts.
Deployer::get()->getConsole()->getHelperSet()->set(new class extends QuestionHelper {
    public function ask(InputInterface $input, OutputInterface $output, Question $question): mixed
    {
        if (!str_contains($question->getQuestion(), 'Direct deploy confirmation:')) {
            return parent::ask($input, $output, $question);
        }

        $answer = parent::ask($input, $output, $question->setTrimmable(false));
        if (!is_string($answer) || !str_ends_with($answer, "\n")) {
            return 'N';
        }

        return substr($answer, 0, str_ends_with($answer, "\r\n") ? -2 : -1);
    }
});

set('direct_policy', []);
option('branch', null, InputOption::VALUE_REQUIRED, 'Deploy a Git branch');
option('commit', null, InputOption::VALUE_REQUIRED, 'Deploy a full commit SHA');
option('restore', null, InputOption::VALUE_REQUIRED, 'Restore a previously deployed full commit SHA');
option('restore-delete', null, InputOption::VALUE_NONE, 'Permit deletion during rollback');

function directPath(string $path, bool $checkProtected = true): string
{
    if (!preg_match('~^[a-zA-Z0-9_.-]+(?:/[a-zA-Z0-9_.-]+)*$~D', $path)
        || array_intersect(explode('/', $path), ['.', '..'])
        || ($checkProtected && directIsProtected($path))) {
        throw new RuntimeException("Unsafe path: $path");
    }

    return $path;
}

function directPatterns(array $patterns): array
{
    $rules = [];
    foreach ($patterns as $pattern) {
        if (!is_string($pattern) || !preg_match('~^[a-zA-Z0-9_.*? -]+(?:/[a-zA-Z0-9_.*? -]+)*$~D', $pattern)
            || array_intersect(explode('/', $pattern), ['.', '..'])) {
            throw new RuntimeException('Unsafe filter pattern');
        }

        // Native rsync **/ needs a slash in this position. Also emit its zero-directory form.
        $variants = [''];
        $segments = explode('/', $pattern);
        foreach ($segments as $index => $segment) {
            $extended = array_map(fn ($prefix) => ltrim("$prefix/$segment", '/'), $variants);
            $variants = $segment === '**' && $index < count($segments) - 1
                ? array_merge($variants, $extended)
                : $extended;
        }
        foreach (array_unique($variants) as $variant) {
            $rules[] = '/' . $variant;
        }
    }

    return array_unique($rules);
}

function directMappings(string $root, array $mappings, array $overrides, bool $delete, bool $poc = false): array
{
    if (!$mappings || array_diff_key($overrides, $mappings)) {
        throw new RuntimeException('Missing mappings or unknown mapping override');
    }

    $resolved = [];
    foreach ($mappings as $name => $mapping) {
        $override = array_key_exists($name, $overrides) ? $overrides[$name] : [];
        if (!is_array($mapping) || !is_array($override)) {
            throw new RuntimeException("Expected mapping fields in $name");
        }
        $mapping = array_replace($mapping, $override);
        if (array_diff(array_keys($mapping), ['source', 'destination', 'include', 'exclude', 'delete', 'delete_paths', 'enabled'])) {
            throw new RuntimeException("Unknown setting in mapping $name");
        }
        foreach (['enabled', 'delete'] as $flag) {
            if (array_key_exists($flag, $mapping) && !is_bool($mapping[$flag])) {
                throw new RuntimeException("Invalid boolean in mapping $name: $flag");
            }
        }
        if (!($mapping['enabled'] ?? true)) {
            continue;
        }
        if (!isset($mapping['source'], $mapping['destination'])
            || !is_string($mapping['source']) || !is_string($mapping['destination'])) {
            throw new RuntimeException("Missing or invalid source or destination in mapping $name");
        }
        foreach (['include', 'exclude', 'delete_paths'] as $filter) {
            if (array_key_exists($filter, $mapping) && (!is_array($mapping[$filter]) || !array_is_list($mapping[$filter]))) {
                throw new RuntimeException("Expected a list for $name.$filter");
            }
        }
        $source = directPath($mapping['source']);
        $destination = str_replace('{{root}}', $root, $mapping['destination']);
        if ($poc) {
            $destination = parse($destination);
        }
        $atRoot = !$poc && $destination === $root;
        $mappingDeletes = $delete && ($mapping['delete'] ?? $poc);
        $deletePaths = $mapping['delete_paths'] ?? [];
        if ($atRoot && (empty($mapping['include']) || ($mappingDeletes && !$deletePaths))) {
            throw new RuntimeException('Root mapping requires an include list and explicit deletion paths');
        }
        $relative = '';
        if (!$atRoot) {
            if (!str_starts_with($destination, "$root/")) {
                throw new RuntimeException("Destination must be below $root");
            }
            $relative = directPath(substr($destination, strlen($root) + 1));
        }
        $protectedPaths = [];
        foreach (get('direct_protected_paths', []) as $protected) {
            if ($relative !== '' && str_starts_with("$relative/", "$protected/")) {
                throw new RuntimeException("Destination is inside protected path: $protected");
            }
            $prefix = $relative === '' ? '' : "$relative/";
            if (str_starts_with($protected, $prefix)) {
                $protectedPaths[] = '/' . substr($protected, strlen($prefix));
            }
        }
        foreach ($deletePaths as $path) {
            if (!is_string($path)) {
                throw new RuntimeException("Invalid deletion path in $name");
            }
            directPath($path);
            if (!in_array("$path/**", $mapping['include'] ?? [], true)) {
                throw new RuntimeException("Deletion path must have an explicit subtree include: $path");
            }
            foreach ($protectedPaths as $protected) {
                if (str_starts_with("/$path/", "$protected/")) {
                    throw new RuntimeException("Deletion path is protected: $path");
                }
            }
        }
        foreach (array_column($resolved, 'destination') as $previous) {
            if (str_starts_with("$previous/", "$destination/") || str_starts_with("$destination/", "$previous/")) {
                throw new RuntimeException('Overlapping destinations');
            }
        }

        $options = ['--checksum', '--itemize-changes'];
        foreach (directProtected() as $entry) {
            $options[] = "--exclude=$entry";
        }
        $excludes = directPatterns($mapping['exclude'] ?? []);
        foreach (array_merge($protectedPaths, $excludes) as $exclude) {
            $options[] = "--exclude=$exclude";
        }
        if ($mappingDeletes && $deletePaths) {
            // Receiver-only rules bound deletion to the named trees. Earlier exclusions still win.
            foreach ($deletePaths as $path) {
                $options[] = "--filter=R /$path/***";
            }
            $options[] = '--filter=P *';
        }
        if (array_key_exists('include', $mapping)) {
            if (!$mapping['include']) {
                throw new RuntimeException("Empty allowlist in mapping $name");
            }
            // Allow traversal. Protect directories so an allowlist only deletes selected files.
            $options[] = '--filter=P */';
            $options[] = '--include=*/';
            foreach (directPatterns($mapping['include']) as $include) {
                $options[] = "--include=$include";
            }
            $options[] = '--exclude=*';
            $options[] = '--prune-empty-dirs';
        }
        if ($mappingDeletes) {
            array_push($options, '--delete', '--delete-delay');
        }
        $entry = compact('source', 'destination', 'options') + ['delete' => $mappingDeletes];
        if ($atRoot || $protectedPaths) {
            $entry['snapshot_excludes'] = $protectedPaths;
            if ($atRoot) {
                $entry['snapshot_excludes'] = array_values(array_unique(array_merge(
                    $protectedPaths,
                    array_filter($excludes, fn (string $path): bool => strpbrk($path, '*?') === false),
                )));
            }
        }
        if ($protectedPaths) {
            $entry['protected_paths'] = $protectedPaths;
        }
        if ($mappingDeletes && $deletePaths) {
            $entry['delete_paths'] = $deletePaths;
        }
        $resolved[] = $entry;
    }

    if (!$resolved) {
        throw new RuntimeException('No enabled mappings');
    }

    return $resolved;
}

function directGuard(): void
{
    // The worker receives Deployer's forwarded options. Check before reading Host configuration.
    if (input()->getOption('option') || count(selectedHosts()) !== 1) {
        throw new RuntimeException('Select exactly one environment without CLI configuration overrides');
    }
}

function directSelection(array $policy, bool $rollback): array
{
    $branch = input()->getOption('branch');
    $commit = input()->getOption('commit');
    $restore = input()->getOption('restore');
    if ($rollback) {
        if (!$policy['rollback'] || $branch !== null || $commit !== null || $restore === null) {
            throw new RuntimeException('Rollback requires permission and --restore only');
        }
        $commit = $restore;
    } elseif ($restore !== null || input()->getOption('restore-delete')
        || ($branch !== null && (!$policy['allow_branch'] && (get('direct_origin', false) || $branch !== $policy['branch'])))
        || ($commit !== null && (!$policy['allow_commit'] || $branch !== null))) {
        throw new RuntimeException('Ref or rollback option forbidden by environment policy');
    }

    if ($commit !== null && !preg_match('/^[0-9a-f]{40}$/D', $commit)) {
        throw new RuntimeException('Expected a full commit SHA');
    }

    return [$branch ?? $policy['branch'], $commit];
}

function directCommit(string $commit): void
{
    if (directGit('cat-file -t ' . quote($commit)) !== 'commit') {
        throw new RuntimeException('SHA must identify a commit object');
    }
}

function directResolve(array $policy, bool $rollback): string
{
    [$branch, $commit] = directSelection($policy, $rollback);
    if ($commit !== null) {
        directCommit($commit);
        return $commit;
    }

    $ref = 'refs/heads/' . $branch;
    directGit('check-ref-format ' . quote($ref));
    return directGit('rev-parse --verify --end-of-options ' . quote("$ref^{commit}"));
}

function directGit(string $arguments): string
{
    return trim(runLocally('git -C ' . quote(get('direct_repository')) . ' ' . $arguments));
}

function directCheckLocal(string $directory, bool $pruneProtected = false, array $protectedPaths = []): void
{
    if (!is_dir($directory) || realpath($directory) !== $directory) {
        throw new RuntimeException("Missing source or symlink: $directory");
    }
    $entries = new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS);
    if ($pruneProtected) {
        $entries = new \RecursiveCallbackFilterIterator($entries, fn ($file) =>
            !directIsProtected($file->getFilename())
            && !in_array(substr($file->getPathname(), strlen($directory)), $protectedPaths, true)
        );
    }
    $files = new \RecursiveIteratorIterator($entries, \RecursiveIteratorIterator::SELF_FIRST);
    foreach ($files as $file) {
        if ($file->isLink() || (!$file->isFile() && !$file->isDir())) {
            throw new RuntimeException("Unsupported local entry: $file");
        }
    }
}

function directArtifact(string $work, array $mappings): string
{
    $sources = [];
    $checksums = [];
    $hasPathProtection = array_column($mappings, 'protected_paths') !== [];
    $excludes = implode(' ', array_map(fn ($name) => '--exclude=' . quote($name), directProtected()));
    foreach ($mappings as $mapping) {
        $source = $mapping['source'];
        $protectedPaths = $mapping['protected_paths'] ?? [];
        directCheckLocal("$work/$source", true, $protectedPaths);
        foreach ($mapping['delete_paths'] ?? [] as $path) {
            $directory = "$work/$source/$path";
            if (!is_dir($directory) || realpath($directory) !== $directory) {
                throw new RuntimeException("Missing source directory for scoped deletion: $path");
            }
        }
        if ($hasPathProtection) {
            // Hash independently when the same source has different protected paths at different destinations.
            $rules = $excludes;
            foreach ($protectedPaths as $path) {
                $rules .= ' --anchored --exclude=' . quote($source . $path);
            }
            $checksums[] = directArtifactHash($work, $rules, [quote($source)]);
        } else {
            $sources[] = quote($source);
        }
    }

    return $hasPathProtection ? hash('sha256', implode("\n", $checksums)) : directArtifactHash($work, $excludes, $sources);
}

function directArtifactHash(string $work, string $excludes, array $sources): string
{
    $result = runLocally('set -o pipefail; tar --sort=name --format=gnu --mtime=@0 --owner=0 --group=0 --numeric-owner ' . $excludes . ' -cf - -C '
        . quote($work) . ' -- ' . implode(' ', $sources) . ' | sha256sum');
    return explode(' ', $result)[0];
}

function directSnapshot(array $mappings): string
{
    $fingerprints = [];
    $mounts = preg_split('/\R/', run('findmnt --raw --noheadings --output TARGET'));
    foreach ($mappings as $mapping) {
        $destination = $mapping['destination'];
        $snapshotExcludes = $mapping['snapshot_excludes'] ?? [];
        foreach ($mounts as $mount) {
            if ($mount === $destination || str_starts_with($mount, "$destination/")) {
                $relative = substr($mount, strlen($destination) + 1);
                $excludedMount = false;
                foreach ($snapshotExcludes as $exclude) {
                    $excludedMount = $excludedMount || str_starts_with("/$relative/", "$exclude/");
                }
                if (!directIsProtected($relative) && !$excludedMount) {
                    throw new RuntimeException("Unprotected mount: $mount");
                }
            }
        }
        $prune = implode(' -o ', array_map(fn ($name) => '-name ' . quote($name), directProtected()));
        $excludes = implode(' ', array_map(fn ($name) => '--exclude=' . quote($name), directProtected()));
        foreach ($snapshotExcludes as $exclude) {
            $prune .= ' -o -path ' . quote($destination . $exclude);
            $excludes .= ' --anchored --exclude=' . quote('.' . $exclude);
        }
        $path = quote($destination);
        $command = <<<SH
            set -euo pipefail
            test -d $path && test -w $path
            test "\$(realpath -e -- $path)" = $path
            filesystem=\$(findmnt --target $path --noheadings --output FSTYPE)
            case "\$filesystem" in nfs|nfs4|'') exit 1;; esac
            invalid=\$(find $path \\( $prune \\) -prune -o \\( ! -type d ! -type f -o -type f -links +1 \\) -print -quit)
            test -z "\$invalid"
            tar --sort=name --format=gnu $excludes -cf - -C $path . | sha256sum
            SH;
        $fingerprints[] = run('bash -c ' . quote($command));
    }

    return hash('sha256', implode("\n", $fingerprints));
}

function directConfirm(string $mode, string $environment, string $sha, bool $rollback, bool $delete): void
{
    if ($rollback && $delete) {
        $mode = 'phrase';
    }
    if ($mode === 'none') {
        return;
    }
    if (!input()->isInteractive()) {
        throw new RuntimeException('Confirmation requires interactive input');
    }

    $operation = $rollback ? 'rollback' : 'deploy';
    $expected = "$operation $environment $sha";
    $answer = $mode === 'phrase'
        ? ask("Direct deploy confirmation: Type exactly: $expected", 'N')
        : ask("Direct deploy confirmation: $expected [y/N]", 'N');
    if (!($mode === 'phrase' ? $answer === $expected : in_array(strtolower($answer), ['y', 'yes'], true))) {
        throw new RuntimeException('Confirmation declined');
    }
}

function directSync(string $work, array $mappings): void
{
    foreach ($mappings as $mapping) {
        upload("$work/{$mapping['source']}/", $mapping['destination'] . '/', [
            'flags' => '-r',
            'options' => $mapping['options'],
            'progress_bar' => false,
            'timeout' => 120,
        ]);
    }
}

function directDiff(string $work, array $mappings, bool $show): array
{
    $host = currentHost();
    $shell = \Deployer\Support\rsync_rsh($host->connectionOptions());
    $count = 0;
    $changedPhp = [];
    foreach ($mappings as $mapping) {
        $source = "$work/{$mapping['source']}";
        $destination = $host->connectionString() . ':' . $mapping['destination'] . '/';
        $arguments = ['-r', '--dry-run', '--out-format=%i|%n', '-e', $shell, ...$mapping['options'], "$source/", $destination];
        // Deployer upload streams output. The preview also needs the itemized lines for lint and verification.
        $diff = trim(runLocally('rsync ' . implode(' ', array_map(quote(...), $arguments))));
        if ($diff === '') {
            continue;
        }
        if ($show) {
            writeln("$source -> $destination");
            writeln($diff);
        }
        foreach (explode("\n", $diff) as $line) {
            ++$count;
            if ($show && get('direct_php_lint', null) && preg_match('/^[<>]f[^|]*\|(.+\.php)$/D', $line, $match)) {
                $file = "$source/{$match[1]}";
                if (!is_file($file) || realpath($file) !== $file) {
                    throw new RuntimeException("Cannot inspect changed PHP file: $file");
                }
                $changedPhp[substr($file, strlen($work) + 1)] = true;
            }
        }
    }

    return [$count, array_keys($changedPhp)];
}

function directInspect(string $work, array $mappings): void
{
    [$count, $files] = directDiff($work, $mappings, true);
    writeln('Changes: ' . $count . ', PHP lint files: ' . count($files));
    $lint = get('direct_php_lint', null);
    if ($files && $lint === 'local') {
        foreach ($files as $file) {
            writeln("PHP CHECK: $file");
            runLocally('php -l ' . quote("$work/$file"), forceOutput: true);
        }
    } elseif ($files) {
        $script = 'for file do printf "PHP CHECK: %s\n" "$file"; php -l "$file" || exit; done';
        $paths = array_map(fn ($file) => quote("/workspace/$file"), $files);
        runLocally('docker run --rm --network none --read-only --mount '
            . quote("type=bind,source=$work,target=/workspace,readonly") . ' --entrypoint sh '
            . quote($lint) . ' -c ' . quote($script) . ' php-lint ' . implode(' ', $paths), forceOutput: true);
    }
    if ($check = get('direct_check', null)) {
        runLocally($check, cwd: $work, forceOutput: true);
    }
}

function directWarnRoot(): void
{
    if (run('id -u') === '0') {
        writeln('<comment>WARNING: Remote SSH commands run as root. File ownership may change, and post_deploy commands run with full privileges.</comment>');
    }
}

function directHistoryFile(string $root): string
{
    $path = quote($root);
    $history = "$root/.direct-history";
    $file = quote($history);
    run("test -d $path && test \"\$(realpath -e -- $path)\" = $path && "
        . "test ! -L $file && { test ! -e $file || { test -f $file && test \"\$(stat -c %h -- $file)\" = 1; }; }");

    return $history;
}

function directPolicy(array $configured): array
{
    $policy = array_replace([
        'branch' => 'main', 'allow_branch' => false, 'allow_commit' => false,
        'commit_scope' => 'branch', 'delete' => false, 'confirmation' => 'none', 'rollback' => false, 'mappings' => [],
    ], $configured);
    foreach (['allow_branch', 'allow_commit', 'delete', 'rollback'] as $flag) {
        if (!is_bool($policy[$flag])) {
            throw new RuntimeException("Invalid boolean policy: $flag");
        }
    }
    if (!in_array($policy['confirmation'], ['none', 'yes', 'phrase'], true)
        || !in_array($policy['commit_scope'], ['branch', 'all'], true)
        || !is_string($policy['branch']) || !is_array($policy['mappings'])) {
        throw new RuntimeException('Invalid branch, commit scope, confirmation or mapping policy');
    }

    return $policy;
}

function directRecord(string $history, string $status, string $sha, string $configuration, string $artifact): void
{
    $record = implode(' ', [gmdate('c'), $status, $sha, $configuration, $artifact]);
    run('umask 077; printf "%s\\n" ' . quote($record) . ' >> ' . quote($history));
}

function directDeploy(string $mode): void
{
    directGuard();
    $rollback = $mode === 'rollback';
    $previewOnly = $mode === 'preview';
    $policy = directPolicy(get('direct_policy'));
    $origin = get('direct_origin', false);
    $root = get('direct_root');
    directPath(substr($root, 1));
    $mappings = $origin ? get('direct_resolved_mappings')
        : directMappings($root, get('direct_mappings'), $policy['mappings'], $policy['delete'], poc: true);
    $delete = in_array(true, array_column($mappings, 'delete'), true);
    if ($rollback && $delete !== input()->getOption('restore-delete')) {
        throw new RuntimeException('Deleting rollback requires --restore-delete and a matching confirmation');
    }

    $postDeploy = get('direct_post_deploy', null);
    $configuration = hash('sha256', json_encode(
        $postDeploy === null ? $mappings : [$mappings, $postDeploy],
        JSON_THROW_ON_ERROR,
    ));
    $tmp = runLocally('mktemp -d');
    $work = "$tmp/tree";
    $lock = get('direct_lock', "$root/.direct-lock");
    $history = "$root/.direct-history";
    $locked = false;
    $started = false;
    try {
        $sha = $origin ? directOrigin($tmp, $policy, $rollback) : directResolve($policy, $rollback);
        runLocally('mkdir ' . quote($work));
        directExtract($tmp, $work, $sha, get('direct_submodules', []));
        directCheckLocal($work);
        if ($build = get('direct_build', null)) {
            runLocally($build, cwd: $work, forceOutput: true);
        }
        $artifact = directArtifact($work, $mappings);
        writeln("Target: " . currentHost()->getAlias() . " $sha");

        directWarnRoot();
        if (!$previewOnly) {
            $history = directHistoryFile($root);
            run('mkdir -- ' . quote($lock));
            $locked = true;
            directHistoryFile($root);
            $file = quote($history);
            if ($rollback) {
                $end = quote("^[^ ]+ success $sha $configuration $artifact$");
                run("test -f $file && grep -Eq -- $end $file");
            }
        }

        $snapshot = directSnapshot($mappings);
        if ($mode !== 'apply') {
            directInspect($work, $mappings);
        }
        if ($previewOnly) {
            return;
        }
        directConfirm($policy['confirmation'], currentHost()->getAlias(), $sha, $rollback, $delete);
        if ($artifact !== directArtifact($work, $mappings)) {
            throw new RuntimeException('Local artifact changed. Run a new preview and confirmation');
        }
        if ($snapshot !== directSnapshot($mappings)) {
            throw new RuntimeException('Destination changed. Run a new preview and confirmation');
        }

        directRecord($history, 'started', $sha, $configuration, $artifact);
        $started = true;
        directSync($work, $mappings);
        if (directDiff($work, $mappings, false)[0] !== 0) {
            throw new RuntimeException('Post-transfer verification found differences');
        }
        if ($postDeploy !== null) {
            invoke('direct:post-deploy');
            directSnapshot($mappings);
            if (directDiff($work, $mappings, false)[0] !== 0) {
                throw new RuntimeException('Post-deploy verification found differences');
            }
        }
        $overlay = in_array(false, array_column($mappings, 'delete'), true)
            || array_column($mappings, 'delete_paths') !== [];
        $status = $rollback ? ($overlay ? 'rollback-overlay' : 'rollback-complete') : 'success';
        directRecord($history, $status, $sha, $configuration, $artifact);
        writeln("Result: $status $sha");
    } catch (\Throwable $failure) {
        if ($started) {
            directRecord($history, 'partial-or-unknown', $sha, $configuration, $artifact);
        }
        throw $failure;
    } finally {
        try {
            if ($locked) {
                run('rmdir -- ' . quote($lock));
            }
        } finally {
            runLocally('rm -rf -- ' . quote($tmp));
        }
    }
}

task('direct:post-deploy', function () {
    run(get('direct_post_deploy'), cwd: get('direct_root'), forceOutput: true);
})->hidden();

foreach (['preview', 'apply', 'deploy', 'rollback'] as $mode) {
    $directTask = task("direct:$mode", fn () => directDeploy($mode));
    if (!getenv('DEPLOY_CORE_PROJECT')) {
        $directTask->verbose();
    }
}

task('direct:history', function () {
    directGuard();
    directWarnRoot();
    $file = quote(directHistoryFile(get('direct_root')));
    writeln(run("if test -f $file; then cat -- $file; fi"));
});

task('direct:local', function () {
    directGuard();
    writeln(runLocally('printf local-ok'));
});
task('direct:remote', function () {
    directGuard();
    run('test "$(id -un)" = ' . quote(get('poc_user', 'deploy')));
    directWarnRoot();
    writeln('remote-ok');
});
task('direct:smoke', ['direct:local', 'direct:remote']);
