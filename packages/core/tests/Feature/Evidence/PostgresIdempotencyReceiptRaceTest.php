<?php

declare(strict_types=1);

use Chatom\Schema\Internal\SpaceTablesBuilder;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\ProcessWorker;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

it('gives one session the receipt and the other a replay without 25P02', function (string $isolation): void {
    $config = TestDatabaseGuard::connectionConfigFromEnvironment();
    TestDatabaseGuard::assertSafeForDestructiveWork($config);
    $prefix = 'rc'.bin2hex(random_bytes(4));
    $lockKey = random_int(1, 2_000_000_000);

    config()->set('database.connections.receipt_race', $config);
    DB::purge('receipt_race');
    $race = DB::connection('receipt_race');
    $space = (new Space)->id('race')->connection('receipt_race')->tablePrefix($prefix);
    $space = spaceRegistryFixture(app(SpaceRegistry::class), $space)->get($space->getId());

    try {
        (new SpaceTablesBuilder)->createTable(space: $space, entity: 'receipts');
        Schema::connection('receipt_race')->create($prefix.'_side', function ($table): void {
            $table->string('id')->primary();
        });
        Schema::connection('receipt_race')->create($prefix.'_gate', function ($table): void {
            $table->integer('id')->primary();
        });
        $race->select('select pg_advisory_lock(?) as locked', [$lockKey]);

        $actors = [
            'A' => startReceiptActor($config, $prefix, $lockKey, 'A', $isolation),
            'B' => startReceiptActor($config, $prefix, $lockKey, 'B', $isolation),
        ];
        waitForRaceGate($race, $prefix);
        usleep(400_000);
        $race->select('select pg_advisory_unlock(?) as unlocked', [$lockKey]);

        $outcomes = [];

        foreach ($actors as $name => $process) {
            $process->wait();
            $outcomes[$name] = decodeReceiptActor($process);
        }

        $encoded = json_encode($outcomes, JSON_THROW_ON_ERROR);

        expect($encoded)->not->toContain('25P02')
            ->and($outcomes['A']['backend_pid'])->not->toBe($outcomes['B']['backend_pid'])
            ->and($outcomes['A']['status'])->toBe('ok')
            ->and($outcomes['A']['code'])->toBe('created')
            ->and($race->table($prefix.'_side')->count())->toBe(1)
            ->and($race->table($space->table('receipts'))->count())->toBe(1)
            ->and($race->table($space->table('receipts'))->value('state'))->toBe('committed');

        $loser = $outcomes['B']['status'];

        expect(in_array($loser, ['ok', 'retry'], true))->toBeTrue();

        if ($loser === 'ok') {
            expect($outcomes['B']['code'])->toBe('replayed');
        } else {
            expect($outcomes['B']['sqlstate'])->toBeIn(['40001', '40P01', '55P03']);
        }
    } finally {
        try {
            $race->select('select pg_advisory_unlock(?) as unlocked', [$lockKey]);
        } catch (Throwable) {
        }

        Schema::connection('receipt_race')->dropIfExists($prefix.'_gate');
        Schema::connection('receipt_race')->dropIfExists($prefix.'_side');
        Schema::connection('receipt_race')->dropIfExists($space->table('receipts'));
        DB::purge('receipt_race');
    }
})->with([
    'read committed',
    'repeatable read',
    'serializable',
])->skip(
    ! TestDatabaseGuard::isPostgresProfile(),
    TestDatabaseGuard::PGSQL_ONLY_REASON,
);

/**
 * @param  array<string, mixed>  $config
 */
function startReceiptActor(array $config, string $prefix, int $lockKey, string $role, string $isolation): Process
{
    $path = sys_get_temp_dir().'/chatom-receipt-'.$prefix.'-'.$role.'.json';
    file_put_contents($path, json_encode([
        'role' => $role,
        'prefix' => $prefix,
        'lock_key' => $lockKey,
        'isolation' => $isolation,
        'connection' => [
            'host' => $config['host'],
            'port' => $config['port'],
            'database' => $config['database'],
            'username' => $config['username'],
            'password' => $config['password'],
        ],
    ], JSON_THROW_ON_ERROR));

    $process = new Process(
        command: [PHP_BINARY, ProcessWorker::bin('receipt-actor.php'), $path],
        cwd: dirname(__DIR__, 3),
        timeout: 25,
    );
    $process->start();

    return $process;
}

function waitForRaceGate(Connection $race, string $prefix): void
{
    $deadline = microtime(true) + 15;

    while (microtime(true) < $deadline) {
        if ($race->table($prefix.'_gate')->count() > 0) {
            return;
        }

        usleep(20_000);
    }

    throw new RuntimeException('Receipt race gate was not reached.');
}

/**
 * @return array<string, mixed>
 */
function decodeReceiptActor(Process $process): array
{
    $output = trim($process->getOutput());
    $line = trim((string) (array_slice(preg_split("/\r\n|\n|\r/", $output) ?: [], -1)[0] ?? ''));
    $decoded = json_decode($line, true);

    if (! is_array($decoded)) {
        throw new RuntimeException($output."\n".$process->getErrorOutput());
    }

    return $decoded;
}
