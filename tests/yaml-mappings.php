<?php

namespace Deployer;

require dirname(__DIR__) . '/deploy.php';

import(__DIR__ . '/mappings.yaml');

// An include-only variant also exercises the default no-delete policy.
host('qa')->set('direct_policy', ['mappings' => [
    'web' => ['include' => ['old.php'], 'exclude' => []],
]]);
