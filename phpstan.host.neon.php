<?php

declare(strict_types=1);
use ChatomTooling\Quality\LegacyHostDeprecatedScope;

require_once __DIR__.'/scripts/quality/LegacyHostDeprecatedScope.php';

return ['services' => [[
    'class' => LegacyHostDeprecatedScope::class,
    'tags' => ['phpstan.deprecations.deprecatedScopeResolver'],
]]];
