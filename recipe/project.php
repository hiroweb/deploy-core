<?php

declare(strict_types=1);

namespace Deployer;

use Composer\InstalledVersions;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

require __DIR__ . '/direct.php';
require __DIR__ . '/project-config.php';

$project = getenv('DEPLOY_CORE_PROJECT');
if (!$project || realpath($project) !== $project || !is_file("$project/deploy.yaml")) {
    throw new RuntimeException('Run this recipe through the project dp CLI');
}
$lock = json_decode(file_get_contents(__DIR__ . '/../composer.lock'), true, flags: JSON_THROW_ON_ERROR);
foreach ($lock['packages'] as $package) {
    $name = $package['name'];
    $reference = $package['dist']['reference'] ?? $package['source']['reference'] ?? null;
    if (!InstalledVersions::isInstalled($name)
        || InstalledVersions::getPrettyVersion($name) !== $package['version']
        || InstalledVersions::getReference($name) !== $reference) {
        throw new RuntimeException("Dependency $name differs from composer.lock; run composer install --working-dir=deploy-core");
    }
}

try {
    $config = Yaml::parseFile("$project/deploy.yaml", Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
    directProject($project, $config);
} catch (\Throwable $error) {
    throw new RuntimeException('Invalid deploy.yaml: ' . $error->getMessage(), previous: $error);
}
