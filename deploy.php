<?php

namespace Deployer;

require __DIR__ . '/recipe/direct.php';

set('direct_repository', getenv('POC_SOURCE') ?: __DIR__);
set('direct_build', './build.sh');
set('direct_mappings', [
    'web' => ['source' => 'dist', 'destination' => '{{direct_root}}/html', 'exclude' => ['**/*.log']],
    'config' => ['source' => 'config', 'destination' => '{{direct_root}}/config'],
]);

$pocHome = getenv('POC_REMOTE_HOME') ?: '/home/deploy';
directPath(substr($pocHome, 1));
set('poc_user', getenv('POC_SSH_USER') ?: 'deploy');

foreach ([
    'production' => ['delete' => true, 'confirmation' => 'phrase', 'rollback' => true],
    'staging' => ['allow_branch' => true],
    'qa' => ['allow_commit' => true, 'confirmation' => 'yes', 'rollback' => true],
    'customer-a' => [
        'delete' => true,
        'mappings' => ['web' => [
            'include' => ['*.php', 'index.php', 'css/**/*.css', 'deep/**/file?.txt'],
            'exclude' => ['**/*.log', 'secret?.php'],
        ]],
    ],
] as $alias => $policy) {
    host($alias)
        ->setHostname(getenv('POC_SSH_HOST') ?: '127.0.0.1')
        ->setRemoteUser(get('poc_user'))
        ->setSshMultiplexing(false)
        ->setForwardAgent(false)
        ->setConfigFile("/dev/null")
        ->setPort((int) (getenv('POC_SSH_PORT') ?: 2222))
        ->setIdentityFile(getenv('POC_SSH_KEY') ?: __DIR__ . '/tests/id_ed25519')
        ->setSshArguments([
            '-o', 'StrictHostKeyChecking=yes',
            '-o', 'UserKnownHostsFile=' . (getenv('POC_KNOWN_HOSTS') ?: __DIR__ . '/tests/known_hosts'),
            '-o', 'BatchMode=yes',
            '-o', 'IdentitiesOnly=yes',
        ])
        ->set('direct_root', "$pocHome/sites/$alias")
        ->set('direct_lock', "$pocHome/.direct-locks/$alias")
        ->set('direct_policy', $policy);
}
