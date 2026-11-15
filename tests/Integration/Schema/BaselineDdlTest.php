<?php

declare(strict_types=1);

use Chatom\Tests\Support\Schema\SchemaDdl;

pest()->group('database-free');

// Released V1 steps and their DDL are immutable. Schema changes require a new step.
it('produces the frozen baseline DDL', function (string $driver): void {
    $actual = SchemaDdl::pretend($driver);
    $golden = dirname(__DIR__, 2).'/Golden/schema/ddl-'.$driver.'.sql';

    if (getenv('CHATOM_GOLDEN_UPDATE') === '1') {
        file_put_contents($golden, $actual);
    }
    expect($actual)->toBe(file_get_contents($golden));
})->with(['sqlite', 'pgsql', 'mysql']);

it('appends the reviewed corrections without altering the frozen V1 DDL', function (string $driver): void {
    $baseline = SchemaDdl::pretend($driver);

    expect(SchemaDdl::pretend($driver, baselineOnly: false))->toStartWith($baseline)
        ->toContain('message_hides')
        ->toContain('last_seen_created_at')
        ->and($baseline)->toContain('chatom_forum_search_projection_state')
        ->and($baseline)->toContain('egress_profile')
        ->and($baseline)->not->toContain('allow_private_network')
        ->and($baseline)->not->toContain('reply_count');
})->with(['sqlite', 'pgsql', 'mysql']);
