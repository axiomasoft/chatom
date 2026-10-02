<?php

declare(strict_types=1);

/*
 * P08.1 (§Ex-1): the five temporary Plugins\Legacy seams become permanent SPI contracts.
 * Applied with Rector RenameClassRector over every package src/tests directory, packages/testkit and tests:
 *
 *   vendor/bin/rector process --config <scratch>/rector-p08.1-rename.php
 *
 * DoctorSliceContributor::sliceCode() → HealthCheck::code() is the only signature change (manual remainder).
 */
return [
    'Chatom\\Plugins\\Legacy\\CapabilityEvaluator' => 'Chatom\\Capabilities\\Contracts\\CapabilityEvaluator',
    'Chatom\\Plugins\\Legacy\\DoctorSliceContributor' => 'Chatom\\Diagnostics\\Contracts\\HealthCheck',
    'Chatom\\Plugins\\Legacy\\MessageContribution' => 'Chatom\\Messages\\Contracts\\MessageContributor',
    'Chatom\\Plugins\\Legacy\\MessagePurgeMember' => 'Chatom\\Messages\\Contracts\\MessagePurgeMember',
    'Chatom\\Plugins\\Legacy\\Pruner' => 'Chatom\\Retention\\Contracts\\RetentionPruner',
];
