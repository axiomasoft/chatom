<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2).'/Support/Bench/DirectRunner.php';

// Forked workers need committed rows (a RefreshDatabase transaction is invisible to them): the committed-baseline group
// commits for real and puts the migrated schema back between tests instead of migrating it again.
pest()->group('committed-baseline');

beforeEach(function (): void {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('pcntl is required by the direct runner.');
    }

    $this->manifest = directRunnerSeed();
});

it('runs a profile with forked workers and produces a valid result', function (string $profile, array $ops): void {
    directRunnerCheck($this->manifest, $profile, $ops);
})->with([
    'poll vote' => ['D-POLL-VOTE', ['vote']],
    'join storm' => ['D-JOIN-STORM', ['member_add', 'member_remove']],
    'unread' => ['D-UNREAD', ['total_unread:R0', 'unread:R0', 'total_unread:R1K', 'unread:R1K', 'total_unread:R100K', 'unread:R100K', 'total_unread:R1M', 'unread:R1M', 'total_unread:RALL', 'unread:RALL']],
    'sweep' => ['D-SWEEP', ['sweep']],
]);
