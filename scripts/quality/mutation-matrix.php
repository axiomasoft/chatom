<?php

declare(strict_types=1);

require_once __DIR__.'/MutationPlan.php';

use ChatomTooling\Quality\MutationPlan;

$plan = MutationPlan::json($argv[1]);
$zones = [];
$packages = [];
foreach ($plan['include'] as $scope) {
    $zones[] = ['package' => $scope['package'], 'zone' => $scope['zone']];
    $packages[$scope['package']] = ['package' => $scope['package']];
}
echo 'zones='.json_encode(['include' => $zones], JSON_THROW_ON_ERROR)."\n";
echo 'packages='.json_encode(['include' => array_values($packages)], JSON_THROW_ON_ERROR)."\n";
echo 'has_scope='.($zones === [] ? 'false' : 'true')."\n";
