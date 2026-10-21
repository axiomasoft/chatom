<?php

declare(strict_types=1);

use Chatom\Bench\Dataset\Layout;
use Chatom\Bench\Dataset\Tier;
use Chatom\Bench\Direct\Profile;
use Chatom\Bench\Direct\ProfileRun;
use Chatom\Bench\Direct\Stage;
use Chatom\Bench\Metrics\Collector;
use Chatom\Bench\Metrics\PgSnapshot;
use Illuminate\Database\Connection;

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

// The profiles D-POLL-VOTE to D-SWEEP are in DirectRunnerSecondTest, so parallel workers share them.
it('runs a profile with forked workers and produces a valid result', function (string $profile, array $ops): void {
    directRunnerCheck($this->manifest, $profile, $ops);
})->with([
    'send' => ['D-SEND-MANY', ['send']],
    'history' => ['D-HISTORY', ['history_first', 'history_deep']],
    'reaction storm' => ['D-REACTION-STORM', ['reaction_remove', 'reaction_add']],
]);

it('reports a worker that dies at boot instead of returning a partial result', function (): void {
    $tier = Tier::mini();
    $profile = new class($tier, new Layout($tier)) extends Profile
    {
        public function id(): string
        {
            return 'D-BROKEN';
        }

        public function primaryOp(): string
        {
            return 'x';
        }

        public function opName(): string
        {
            return 'x';
        }

        public function boot(int $worker, Stage $stage): void
        {
            throw new RuntimeException('boom');
        }

        public function iteration(int $worker): ?string
        {
            return 'x';
        }
    };

    (new ProfileRun(Collector::connection()))->execute($profile, $tier, $this->manifest->sha256(), sys_get_temp_dir().'/bench-raw-'.uniqid(), Layout::DEFAULT_SEED, ['reps' => 1, 'workers' => 1, 'warmup' => 0.0, 'duration' => 1.0]);
})->throws(RuntimeException::class, 'exited abnormally');

it('collects PostgreSQL counters without installing an unusable statements extension', function (bool $present, string $preloaded, bool $usable, bool $install): void {
    $db = Mockery::mock(Connection::class);
    $db->shouldReceive('getDriverName')->once()->andReturn('pgsql');
    $db->shouldReceive('scalar')->once()
        ->with("SELECT count(*) FROM pg_extension WHERE extname = 'pg_stat_statements'")
        ->andReturn($present ? 1 : 0);

    if (! $present) {
        $db->shouldReceive('scalar')->once()
            ->with("SELECT current_setting('shared_preload_libraries')")
            ->andReturn($preloaded);
    }

    if ($install) {
        $db->shouldReceive('statement')->once()->with('CREATE EXTENSION IF NOT EXISTS pg_stat_statements')->andReturn(true);
    } else {
        $db->shouldNotReceive('statement');
    }

    $statements = [];

    if ($usable) {
        $db->shouldReceive('select')->once()->with('SELECT 1 FROM pg_stat_statements LIMIT 1')->andReturn([(object) ['?column?' => 1]]);
        $statements['42'] = [
            'calls' => 7,
            'total_exec_time' => 2.5,
            'rows' => 3,
            'shared_blks_hit' => 4,
            'shared_blks_read' => 1,
            'wal_bytes' => 20,
            'query' => 'SELECT * FROM messages',
        ];
        $db->shouldReceive('select')->once()
            ->with(Mockery::on(static fn (string $sql): bool => str_contains($sql, 'FROM pg_stat_statements WHERE dbid =')))
            ->andReturn([(object) ['queryid' => '42', ...$statements['42']]]);
    } elseif ($present) {
        $db->shouldReceive('select')->once()->with('SELECT 1 FROM pg_stat_statements LIMIT 1')
            ->andThrow(new RuntimeException('pg_stat_statements must be loaded via shared_preload_libraries'));
    } else {
        $db->shouldNotReceive('select');
    }

    $database = ['blks_hit' => 12, 'blks_read' => 5, 'deadlocks' => 1, 'xact_commit' => 9, 'xact_rollback' => 2];
    $db->shouldReceive('scalar')->once()->with('SELECT wal_bytes::bigint FROM pg_stat_wal')->andReturn(1234);
    $db->shouldReceive('selectOne')->once()
        ->with('SELECT blks_hit, blks_read, deadlocks, xact_commit, xact_rollback FROM pg_stat_database WHERE datname = current_database()')
        ->andReturn((object) $database);

    expect(PgSnapshot::capture($db))->toBe(['statements' => $statements, 'wal_bytes' => 1234, 'database' => $database]);
})->with([
    'missing and not preloaded' => [false, '', false, false],
    'only another library is preloaded' => [false, 'auto_explain, other_pg_stat_statements', false, false],
    'missing but preloaded' => [false, 'auto_explain, pg_stat_statements', true, true],
    'preloaded by quoted library path' => [false, 'auto_explain, "$libdir/pg_stat_statements.so"', true, true],
    'already installed and usable' => [true, '', true, false],
    'already installed but unavailable' => [true, '', false, false],
]);
