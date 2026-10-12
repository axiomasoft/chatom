<?php

declare(strict_types=1);

use Chatom\Bench\Dataset\Generator;
use Chatom\Bench\Dataset\Layout;
use Chatom\Bench\Dataset\Tier;
use Chatom\Bench\Direct\Profile;
use Chatom\Bench\Direct\ProfileCatalog;
use Chatom\Bench\Direct\ProfileRun;
use Chatom\Bench\Direct\Stage;
use Chatom\Bench\Metrics\Collector;
use Chatom\Bench\Results\ResultFile;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Illuminate\Contracts\Encryption\StringEncrypter;

// Forked workers need committed rows (a RefreshDatabase transaction is invisible to them): the committed-baseline group
// commits for real and puts the migrated schema back between tests instead of migrating it again.
pest()->group('committed-baseline');

beforeEach(function (): void {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('pcntl is required by the direct runner.');
    }

    $generator = new Generator(Tier::mini(), app(SpaceDefinitions::class), app(SpaceTransactions::class), app(StringEncrypter::class));
    $this->manifest = $generator->run();
});

it('runs a profile with forked workers and produces a valid result', function (string $profile, array $ops): void {
    $tier = Tier::mini();
    $raw = sys_get_temp_dir().'/bench-raw-'.uniqid();
    $run = new ProfileRun(Collector::connection());

    $result = $run->execute(
        ProfileCatalog::load()->make($profile, $tier, new Layout($tier)),
        $tier,
        $this->manifest->sha256(),
        $raw,
        Layout::DEFAULT_SEED,
        ['reps' => 1, 'workers' => 2, 'warmup' => 0.0, 'duration' => 2.0],
    );

    expect(ResultFile::violations($result))->toBe([])
        ->and($result['reps'][0]['errors'])->toBe(0)
        ->and($result['reps'][0]['ops'])->toBeGreaterThan(0)
        ->and(array_keys($result['summary']))->toEqualCanonicalizing($ops)
        ->and($result['profile']['driver'])->toBe('direct')
        ->and($result['dataset']['manifest_sha256'])->toBe($this->manifest->sha256())
        ->and($result['raw']['sha256'])->toHaveLength(64)
        ->and(glob($raw.'/rep1/stage0/w*.ndjson'))->toHaveCount(2);
})->with([
    'send' => ['D-SEND-MANY', ['send']],
    'history' => ['D-HISTORY', ['history_first', 'history_deep']],
    'reaction storm' => ['D-REACTION-STORM', ['reaction_remove', 'reaction_add']],
    'poll vote' => ['D-POLL-VOTE', ['vote']],
    'join storm' => ['D-JOIN-STORM', ['member_add', 'member_remove']],
    'unread' => ['D-UNREAD', ['total_unread:R0', 'unread:R0', 'total_unread:R1K', 'unread:R1K', 'total_unread:R100K', 'unread:R100K', 'total_unread:R1M', 'unread:R1M', 'total_unread:RALL', 'unread:RALL']],
    'sweep' => ['D-SWEEP', ['sweep']],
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
