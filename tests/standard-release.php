<?php

namespace Deployer;

require dirname(__DIR__) . '/deploy.php';

import('recipe/deploy/setup.php');
import('recipe/deploy/release.php');
import('recipe/deploy/symlink.php');

set('deploy_path', (getenv('POC_REMOTE_HOME') ?: '/home/deploy') . '/release-comparison');
set('current_path', '{{deploy_path}}/current');
set('bin/symlink', 'ln -nfs');
set('user', 'integration');
set('target', 'fixture');

task('comparison:upload', function () {
    upload(get('direct_repository') . '/config/', get('release_path') . '/');
});
task('comparison:release', ['deploy:setup', 'deploy:release', 'comparison:upload', 'deploy:symlink']);
