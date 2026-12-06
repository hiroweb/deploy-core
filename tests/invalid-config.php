<?php

namespace Deployer;

require dirname(__DIR__) . '/deploy.php';

$mapping = match (getenv('POC_INVALID_CONFIG')) {
    'empty' => ['include' => []],
    'parent' => ['source' => '../dist'],
    'absolute' => ['include' => ['/index.php']],
    'outside' => ['destination' => '/home/deploy/sites/production/html'],
    'overlap' => ['destination' => '{{direct_root}}/config/nested'],
};

host('customer-a')->set('direct_policy', ['mappings' => ['web' => $mapping]]);
