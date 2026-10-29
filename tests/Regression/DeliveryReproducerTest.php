<?php

declare(strict_types=1);

use Chatom\Outbox\OutboxWriter;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Testkit\SchemaFixtures;
use Chatom\Tests\Support\Outbox\RelayFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

function delivHarnessConfig(): array
{
    return TestDatabaseGuard::connectionConfigFromEnvironment();
}

/**
 * Kill the production writer after it locks a durable intent and before fan-out.
 * The committed intent must stay open and a retry must create each destination once.
 */
it('REG-N02: crash after claim and before fan-out leaves recoverable work', function (): void {
    RelayFixture::boot();
    $space = (new Space)->id('regn02')->tablePrefix('regn02_'.bin2hex(random_bytes(4)));
    $space = spaceRegistryFixture(app(SpaceRegistry::class), $space)->get('regn02');
    $schema = new SchemaFixtures;
    $schema->migrate($space);
    $connection = DB::connection($space->connectionName());
    $eventId = 'reg-n02:'.bin2hex(random_bytes(8));
    $marker = tempnam(sys_get_temp_dir(), 'reg-n02-');
    $child = null;

    try {
        $writer = app(OutboxWriter::class);
        $writer->stage($space, 'test.relay.accepted', $eventId, []);
        $connection->table($space->table('outbox_deliveries'))->delete();
        $connection->table($space->table('outbox'))->where('event_id', $eventId)->update(['status' => 'open']);
        // No inherited PDO socket may cross fork: parent and child reconnect independently.
        foreach (DB::getConnections() as $open) {
            $open->disconnect();
        }
        $child = pcntl_fork();
        expect($child)->toBeGreaterThanOrEqual(0);

        if ($child === 0) {
            DB::listen(static function (QueryExecuted $query) use ($space, $marker): void {
                if (str_contains($query->sql, $space->table('outbox')) && str_contains(strtolower($query->sql), 'for update')) {
                    file_put_contents($marker, 'locked-before-fanout');
                    posix_kill(getmypid(), SIGKILL);
                }
            });
            $writer->stage($space, 'test.relay.accepted', $eventId, []);
            exit(1);
        }
        pcntl_waitpid($child, $status);
        $child = null;
        expect(pcntl_wifsignaled($status))->toBeTrue()
            ->and(pcntl_wtermsig($status))->toBe(SIGKILL)
            ->and(file_get_contents($marker))->toBe('locked-before-fanout')
            ->and($connection->table($space->table('outbox'))->where('event_id', $eventId)->value('status'))->toBe('open')
            ->and($connection->table($space->table('outbox_deliveries'))->count())->toBe(0);
        $writer->stage($space, 'test.relay.accepted', $eventId, []);
        $writer->stage($space, 'test.relay.accepted', $eventId, []);
        expect($connection->table($space->table('outbox'))->where('event_id', $eventId)->count())->toBe(1)
            ->and($connection->table($space->table('outbox'))->where('event_id', $eventId)->value('status'))->toBe('fanned')
            ->and($connection->table($space->table('outbox_deliveries'))->count())->toBe(3);
    } finally {
        if ($child !== null && $child > 0) {
            posix_kill($child, SIGKILL);
            pcntl_waitpid($child, $status);
        }
        unlink($marker);
        $schema->rollback($space);
    }
})->skip(
    ! TestDatabaseGuard::isPostgresProfile(),
    TestDatabaseGuard::PGSQL_ONLY_REASON,
);

/**
 * Concurrent rejoin of one member must leave member_count equal to one active
 * row, not a lost-update double increment.
 */
it('REG-CH-007: concurrent rejoin keeps member_count aligned with the active roster', function (): void {
    // The product proof lives in the core package suite since the suites were relocated.
    $root = dirname(__DIR__, 2);
    $primary = DB::connection();
    TestDatabaseGuard::assertSafeForDestructiveWork($primary->getConfig());
    $database = substr($primary->getDatabaseName(), 0, 30).'_regch007_'.bin2hex(random_bytes(6)).'_test';
    $primary->statement('CREATE DATABASE "'.$database.'"');
    $process = new Process(
        [PHP_BINARY, 'vendor/bin/pest', 'tests/Integration/Composition/Packages/core/Feature/Evidence/PostgresMembershipTransitionRaceTest.php', '--filter=linearizes concurrent rejoin', '--no-coverage'],
        $root,
        array_merge($_ENV, $_SERVER, [
            'APP_ENV' => 'testing',
            'CHATOM_TEST_DESTRUCTIVE_OPT_IN' => '1',
            'DB_DATABASE' => $database,
            'CHATOM_TEST_DB_PER_PROCESS' => false,
        ]),
    );

    try {
        $process->setTimeout(120);
        $process->run();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput().$process->getOutput());
    } finally {
        $primary->statement('DROP DATABASE "'.$database.'" WITH (FORCE)');
    }
})->skip(
    ! TestDatabaseGuard::isPostgresProfile(),
    TestDatabaseGuard::PGSQL_ONLY_REASON,
);
