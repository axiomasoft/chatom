<?php

declare(strict_types=1);

use Chatom\Tests\Support\Schema\SchemaDdl;

// Released V1 steps and their DDL are immutable. Schema changes require a new step.
it('produces the frozen baseline DDL', function (string $driver): void {
    $actual = SchemaDdl::pretend($driver);
    $golden = dirname(__DIR__, 2).'/Golden/schema/ddl-'.$driver.'.sql';

    if (getenv('CHATOM_GOLDEN_UPDATE') === '1') {
        file_put_contents($golden, $actual);
    }
    expect($actual)->toBe(file_get_contents($golden));
})->with(['sqlite', 'pgsql', 'mysql']);

it('appends the egress profile step to the immutable V1 DDL on every driver', function (string $driver): void {
    $baseline = SchemaDdl::pretend($driver);
    $current = SchemaDdl::pretend($driver, baselineOnly: false);
    expect($current)->toStartWith($baseline)
        ->and(substr($current, strlen($baseline)))->toContain('egress_profile', 'allow_private_network');
})->with(['sqlite', 'pgsql', 'mysql']);

it('drops the unused reply counter only in an appended schema step', function (string $driver): void {
    $baseline = SchemaDdl::pretend($driver);
    $current = SchemaDdl::pretend($driver, baselineOnly: false);

    expect($baseline)->toContain('reply_count')
        ->and($current)->toStartWith($baseline)
        ->and(substr($current, strlen($baseline)))->toMatch('/alter table .*messages.* drop (?:column )?[`"]?reply_count/i');
})->with(['sqlite', 'pgsql', 'mysql']);
