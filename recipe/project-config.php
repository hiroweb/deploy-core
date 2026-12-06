<?php

declare(strict_types=1);

namespace Deployer;

use RuntimeException;

function directKeys(array $values, array $allowed): void
{
    if ($unknown = array_diff(array_keys($values), $allowed)) {
        throw new RuntimeException('Unknown keys: ' . implode(', ', $unknown));
    }
}

function directList(array $values): array
{
    if (!array_is_list($values) || array_filter($values, fn ($item) => !is_string($item) || $item === '')) {
        throw new RuntimeException('Expected a list of nonempty strings');
    }

    return $values;
}

function directRoot(string $path): string
{
    if (!str_starts_with($path, '/') || substr_count($path, '/') < 2
        || in_array($path, ['/var/www', '/var/tmp'], true)
        || preg_match('~^/(?:bin|boot|dev|etc|lib[^/]*|proc|root|run|sbin|sys|usr)(?:/|$)~', $path)) {
        throw new RuntimeException("Expected a dedicated absolute remote root: $path");
    }
    directPath(substr($path, 1));

    return $path;
}

function directProject(string $project, array $config): void
{
    directKeys($config, ['mappings', 'environments', 'build', 'check', 'php_lint', 'submodules', 'protect', 'protect_paths', 'data_scope', 'post_deploy']);
    if (empty($config['environments']) || empty($config['mappings'])) {
        throw new RuntimeException('Define environments and mappings');
    }

    if (!is_array($config['mappings']) || !is_array($config['environments'])) {
        throw new RuntimeException('Mappings and environments must be objects');
    }
    foreach ($config['mappings'] as $name => $mapping) {
        if (!is_string($name) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/D', $name)) {
            throw new RuntimeException("Invalid mapping name: $name");
        }
        directKeys($mapping, ['source', 'destination', 'include', 'exclude', 'enabled', 'delete', 'delete_paths']);
    }
    $protected = directList($config['protect'] ?? []);
    foreach ($protected as $pattern) {
        if (!preg_match('/^[A-Za-z0-9_.?*-]+$/D', $pattern) || $pattern === '.' || $pattern === '..') {
            throw new RuntimeException("Invalid protected basename pattern: $pattern");
        }
    }
    $paths = directList($config['protect_paths'] ?? []);
    foreach ($paths as $path) {
        directPath($path, checkProtected: false);
    }
    $dataScope = $config['data_scope'] ?? 'basename';
    if (!in_array($dataScope, ['basename', 'root'], true)) {
        throw new RuntimeException('data_scope must be basename or root');
    }
    if ($dataScope === 'root') {
        $paths[] = 'data';
    }
    set('direct_data_scope', $dataScope);
    set('direct_protected_paths', array_values(array_unique($paths)));
    set('direct_protected', $protected);
    set('direct_repository', $project);
    set('direct_origin', true);
    $roots = [];
    foreach ($config['environments'] as $alias => $env) {
        if (!is_string($alias) || in_array($alias, ['history', 'rollback'], true) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/D', $alias)) {
            throw new RuntimeException("Invalid environment name: $alias");
        }
        directKeys($env, ['ssh', 'root', 'branch', 'allow_branch', 'allow_commit', 'commit_scope',
            'delete', 'confirmation', 'rollback', 'mappings', 'build', 'check', 'post_deploy', 'php_lint', 'submodules']);
        $ssh = $env['ssh'] ?? [];
        directKeys($ssh, ['host', 'user', 'port', 'config_file', 'identity_file', 'known_hosts']);
        foreach (['host', 'user'] as $key) {
            if (isset($ssh[$key]) && !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*$/D', $ssh[$key])) {
                throw new RuntimeException("Invalid SSH $key");
            }
        }
        if (empty($ssh['host'])) {
            throw new RuntimeException("Missing SSH host for $alias");
        }
        if (isset($ssh['port']) && (!is_int($ssh['port']) || $ssh['port'] < 1 || $ssh['port'] > 65535)) {
            throw new RuntimeException('Invalid SSH port');
        }
        $root = directRoot($env['root']);
        // Different SSH aliases can refer to the same server. Keep roots disjoint for identical aliases.
        foreach ($roots[$ssh['host']] ?? [] as $previous) {
            if (str_starts_with("$previous/", "$root/") || str_starts_with("$root/", "$previous/")) {
                throw new RuntimeException('Environment roots overlap on the same SSH host');
            }
        }
        $roots[$ssh['host']][] = $root;
        $host = host($alias)->setHostname($ssh['host'])->setSshMultiplexing(false)->setForwardAgent(false);
        $arguments = ['-o', 'StrictHostKeyChecking=yes', '-o', 'BatchMode=yes'];
        foreach (['config_file' => 'setConfigFile', 'identity_file' => 'setIdentityFile', 'known_hosts' => null] as $key => $setter) {
            if (isset($ssh[$key])) {
                if (!is_string($ssh[$key]) || !preg_match('~^/[A-Za-z0-9_./-]+$~D', $ssh[$key])) {
                    throw new RuntimeException("SSH $key must be an absolute path without spaces");
                }
                if ($setter !== null) {
                    $host->$setter($ssh[$key]);
                } else {
                    array_push($arguments, '-o', 'UserKnownHostsFile=' . $ssh[$key]);
                }
            }
        }
        if (isset($ssh['user'])) {
            $host->setRemoteUser($ssh['user']);
        }
        if (isset($ssh['port'])) {
            $host->setPort($ssh['port']);
        }

        $policy = array_intersect_key($env, array_flip(['branch', 'allow_branch', 'allow_commit',
            'commit_scope', 'delete', 'confirmation', 'rollback', 'mappings']));
        $policy = directPolicy($policy);
        $mappings = directMappings($root, $config['mappings'], $policy['mappings'], $policy['delete']);
        $host->setSshArguments($arguments)
            ->set('direct_root', $root)
            ->set('direct_policy', $policy)
            ->set('direct_resolved_mappings', $mappings);

        foreach (['build', 'check', 'post_deploy'] as $key) {
            $value = array_key_exists($key, $env) ? $env[$key] : ($config[$key] ?? null);
            if ($value !== null && (!is_string($value) || trim($value) === '')) {
                throw new RuntimeException("$key must be a shell command or null");
            }
            $host->set("direct_$key", $value);
        }
        $lint = array_key_exists('php_lint', $env) ? $env['php_lint'] : ($config['php_lint'] ?? null);
        if ($lint !== null && (!is_string($lint) || !preg_match('~^(local|[A-Za-z0-9][A-Za-z0-9_./:@-]*)$~D', $lint))) {
            throw new RuntimeException('php_lint must be local, a Docker image or null');
        }
        $host->set('direct_php_lint', $lint);
        $modules = directList($env['submodules'] ?? $config['submodules'] ?? []);
        foreach ($modules as $module) {
            directPath($module);
        }
        $host->set('direct_submodules', $modules);
    }
}
