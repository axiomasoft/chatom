<?php

declare(strict_types=1);

use Chatom\Bench\Dataset\Layout;
use Chatom\Bench\Dataset\Tier;
use Chatom\Bench\Direct\Profile;
use Chatom\Bench\Direct\ProfileRun;
use Chatom\Bench\Direct\Stage;
use Chatom\Bench\Metrics\Collector;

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
