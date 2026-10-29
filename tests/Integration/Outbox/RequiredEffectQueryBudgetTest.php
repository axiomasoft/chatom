<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Broadcasting\Internal\Pipeline\PublishMessageCreated;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Operations\Contracts\Stage;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Realtime\Contracts\PresenceStore;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\DriverTesting;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Fixtures\Api\PushFixture as F;
use Chatom\Tests\Fixtures\Budgets\DeliveryBudget;

pest()->group('committed-baseline');

beforeEach(function (): void {
    F::boot(['chatom.drivers.broadcast' => 'null', 'chatom.drivers.search' => 'null']);
    expect(app(RuntimeDefinitions::class)->plugins->order)->toContain('chatom.webhooks');
    expect(F::db()->getSchemaBuilder()->hasTable('chatom_webhook_deliveries'))->toBeTrue();
});

function requiredEffectRegistry(): array
{
    return json_decode(file_get_contents(dirname(__DIR__, 2).'/Fixtures/Architecture/effect-budgets.json'), true, flags: JSON_THROW_ON_ERROR);
}

it('bounds required send work by destinations for N=1 100 10000 with paired observations', function (): void {
    $proofObservations = [];
    $transport = new class implements BroadcastDriver
    {
        public int $calls = 0;

        public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void
        {
            $this->calls++;
        }

        public function toUser(ActorRef $actor, string $event, array $payload): void
        {
            $this->calls++;
        }

        public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void
        {
            $this->calls++;
        }
    };
    DriverTesting::register(app(), 'broadcast', 'budget', static fn () => $transport);
    // Lose only the best-effort accelerator, as in DurableBroadcastTest; the committed obligation is unchanged.
    app()->bind(PublishMessageCreated::class, static function (): Stage {
        throw new RuntimeException('lost wakeup');
    });
    $observations = $counts = [];
    $registry = requiredEffectRegistry();
    foreach ($registry['push']['send']['roster_sizes'] as $n) {
        $pair = [];
        foreach (['disabled', 'enabled'] as $mode) {
            ChatomConfig::override(['chatom.drivers.push' => $mode === 'enabled' ? 'probe' : 'null', 'chatom.drivers.broadcast' => $mode === 'enabled' ? 'budget' : 'null']);
            $presenceReads = 0;
            $presence = Mockery::mock(PresenceStore::class);
            $presence->shouldReceive('exists')->andReturnUsing(static function () use (&$presenceReads): bool {
                $presenceReads++;

                return false;
            });
            app()->instance(PresenceStore::class, $presence);
            $channel = F::channel($n);
            F::db()->enableQueryLog();
            F::db()->flushQueryLog();
            $started = hrtime(true);
            F::send($channel);
            $elapsed = (hrtime(true) - $started) / 1e6;
            $queries = F::db()->getQueryLog();
            F::db()->disableQueryLog();
            $delivery = array_values(array_filter($queries, static fn ($q): bool => str_contains($q['query'], 'outbox_deliveries')));
            $writes = array_values(array_filter($delivery, static fn ($q): bool => str_starts_with(strtolower($q['query']), 'insert')));
            $pushWrites = count(array_filter($writes, static fn ($q): bool => in_array('core.push.fanout', $q['bindings'], true)));
            $broadcastWrites = count(array_filter($writes, static fn ($q): bool => in_array('core.broadcast', $q['bindings'], true)));
            $roster = array_values(array_filter($queries, static fn ($q): bool => str_starts_with(strtolower($q['query']), 'select') && str_contains($q['query'], 'chatom_members')));
            $pair[$mode] = ['queries' => count($queries), 'delivery_sql' => count($delivery), 'roster_sql' => array_column($roster, 'query'), 'send_ms' => $elapsed, 'memory_bytes' => memory_get_usage(true)];
            $families = DeliveryBudget::families($queries, $registry, $mode === 'enabled' ? ['baseline_send', 'push', 'broadcast'] : []);
            $pair[$mode]['families'] = $families;
            foreach ($families as $family => $measurement) {
                if (! $measurement['enabled']) {
                    expect($measurement['sql'], $family.' disabled delivery SQL')->toBe($registry['families'][$family]['disabled_delivery_sql']);
                }
            }

            if ($mode === 'disabled') {
                expect($delivery)->toBe([]);
            } else {
                $parents = F::rows()->count();
                $broadcast = F::rows('core.broadcast')->count();
                expect($parents)->toBe(1)->and($broadcast)->toBe(1)->and($pushWrites)->toBe(1)->and($broadcastWrites)->toBe(1)
                    ->and($roster)->toHaveCount(count($pair['disabled']['roster_sql']))
                    ->and(array_column($roster, 'query'))->toBe($pair['disabled']['roster_sql'])
                    ->and(F::$sent)->toBe([])->and(F::$bulk)->toBe([])->and($transport->calls)->toBe(0)->and($presenceReads)->toBe(0);
                $claim = array_values(array_filter(app(DeliveryLeases::class)->claim(F::space(), 100), static fn ($claim): bool => $claim->record->key === 'core.push.fanout'))[0];
                app(DeliveryRelay::class)->dispatch($claim);
                $children = F::rows('core.push')->where('source_id', $claim->record->source->sourceId)->count();
                $sample = ['families' => $families, 'destinations' => 1, 'broadcast_rows' => $broadcast, 'broadcast_commands' => $broadcastWrites,
                    'push' => ['parent_intent_writes' => $pushWrites, 'transaction_roster_reads' => count($roster) - count($pair['disabled']['roster_sql']), 'transaction_presence_reads' => $presenceReads], 'worker_children' => $children, 'synchronous_recipient_calls' => count(F::$sent) + count(F::$bulk) + $transport->calls];
                // The raw roster page can include the sender, who is excluded from push children.
                expect(ConformanceProofControl::observeFindings(DeliveryBudget::violations($sample, $registry), $proofObservations, 'attempt-1'))->toBe([])->and($children)->toBeGreaterThan(0)->toBeLessThanOrEqual(min(100, $n));
            }
            app(DeliveryLeases::class)->rows(F::space())->delete();
        }
        $counts[] = [$pair['disabled']['queries'], $pair['enabled']['queries']];
        $observations[] = ['n' => $n, 'pair' => $pair, 'verdict' => 'OBSERVED', 'limit' => null, 'reason' => 'same-process send pair; descriptive only, no latency or memory threshold'];
    }
    expect(array_unique(array_map('json_encode', $counts)))->toHaveCount(1);
    $directory = dirname(__DIR__, 3).'/var/quality/p5-3';

    if (! is_dir($directory)) {
        mkdir($directory, 0755, true);
    }
    file_put_contents($directory.'/required-effects-'.F::db()->getDriverName().'.json', json_encode($observations, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
    ConformanceProofControl::verifyFindings('tests/Integration/Outbox/RequiredEffectQueryBudgetTest.php::bounds required send work by destinations for N=1 100 10000 with paired observations', 'owning-detector-findings/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('detects actual extra disabled ledger SQL during send including Webhooks', function (string $family): void {
    ChatomConfig::override(['chatom.drivers.push' => 'null']);
    $channel = F::channel();
    app()->bind(PublishMessageCreated::class, static function () use ($family): Stage {
        $query = F::db()->table($family === 'webhooks' ? 'chatom_webhook_deliveries' : 'chatom_outbox_deliveries');

        if (! in_array($family, ['baseline_send', 'webhooks'], true)) {
            $query->where('consumer_key', 'core.'.$family);
        }
        $query->count();

        throw new RuntimeException('lost wakeup with injected disabled SQL');
    });
    F::db()->enableQueryLog();
    F::db()->flushQueryLog();
    F::send($channel);
    $families = DeliveryBudget::families(F::db()->getQueryLog(), requiredEffectRegistry(), []);
    F::db()->disableQueryLog();
    $sample = ['families' => $families, 'destinations' => 1, 'broadcast_rows' => 0, 'broadcast_commands' => 0,
        'push' => ['parent_intent_writes' => 1, 'transaction_roster_reads' => 0, 'transaction_presence_reads' => 0], 'worker_children' => 0, 'synchronous_recipient_calls' => 0];
    expect($families[$family]['sql'])->toBeGreaterThan(0)
        ->and(DeliveryBudget::violations($sample, requiredEffectRegistry()))->toContain($family.': disabled destination SQL');
})->with(array_keys(requiredEffectRegistry()['families']));

it('detects disabled SQL member fanout synchronous work and oversized pages', function (): void {
    $proofObservations = [];
    $registry = requiredEffectRegistry();
    $sample = ['families' => [], 'destinations' => 1, 'broadcast_rows' => 1, 'broadcast_commands' => 1, 'push' => ['parent_intent_writes' => 1, 'transaction_roster_reads' => 0, 'transaction_presence_reads' => 0], 'worker_children' => 100, 'synchronous_recipient_calls' => 0];
    foreach (array_keys($registry['families']) as $family) {
        $sample['families'][$family] = ['enabled' => false, 'sql' => 0];
        $bad = $sample;
        $bad['families'][$family]['sql'] = 1;
        expect(ConformanceProofControl::observeFindings(DeliveryBudget::violations($bad, $registry), $proofObservations, 'disabled-sql:'.$family))->toContain($family.': disabled destination SQL');
    }
    expect(ConformanceProofControl::observeFindings(DeliveryBudget::violations($sample, $registry), $proofObservations, 'clean-sample'))->toBe([]);
    $missing = $sample;
    $missing['families'] = [];
    foreach (array_keys($registry['families']) as $family) {
        expect(ConformanceProofControl::observeFindings(DeliveryBudget::violations($missing, $registry), $proofObservations, 'missing:'.$family))->toContain($family.': missing measurement');
    }
    foreach (['broadcast_rows' => 10000, 'broadcast_commands' => 2, 'worker_children' => 101, 'synchronous_recipient_calls' => 1] as $axis => $value) {
        $bad = $sample;
        $bad[$axis] = $value;
        expect(ConformanceProofControl::observeFindings(DeliveryBudget::violations($bad, $registry), $proofObservations, 'axis:'.$axis))->not->toBeEmpty();
    }
    foreach (['parent_intent_writes' => 2, 'transaction_roster_reads' => 1, 'transaction_presence_reads' => 1] as $axis => $value) {
        $bad = $sample;
        $bad['push'][$axis] = $value;
        expect(ConformanceProofControl::observeFindings(DeliveryBudget::violations($bad, $registry), $proofObservations, 'push:'.$axis))->toContain('push: '.$axis);
    }
    ConformanceProofControl::verifyFindings('tests/Integration/Outbox/RequiredEffectQueryBudgetTest.php::detects disabled SQL member fanout synchronous work and oversized pages', 'owning-detector-findings/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});
