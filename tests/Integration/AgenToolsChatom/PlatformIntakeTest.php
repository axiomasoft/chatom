<?php

declare(strict_types=1);

use AgenTools\Chatom\AssistantProvider;
use AgenTools\Chatom\Bridge\AgentRouteGuard;
use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Bridge\IncomingConsumer;
use AgenTools\Chatom\Contracts\AssistantDirectory;
use AgenTools\Chatom\Contracts\IncomingInbox;
use AgenTools\Chatom\Contracts\IncomingSelection;
use AgenTools\Chatom\Data\IncomingInput;
use AgenTools\Chatom\Data\IncomingTarget;
use AgenTools\Chatom\Platform\IntakeContext;
use AgenTools\Chatom\Platform\PostgresInbox;
use AgenTools\Chatom\TranscriptPlugin;
use AgenTools\Chatom\TranscriptServiceProvider;
use AgenToolsPlatform\Core\Common\InputPayload;
use AgenToolsPlatform\Core\Common\PayloadHash;
use AgenToolsPlatform\Postgres\Inbox\IntakeRepository;
use AgenToolsPlatform\Postgres\Migrator;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Data\SendMessage;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Plugins\Plugins;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Tests\Fixtures\AgenToolsChatom\HumanProvider;
use Chatom\Tests\Fixtures\AgenToolsChatom\OwnerContractsDouble;
use Chatom\Tests\Fixtures\AgenToolsChatom\PlatformIntakeFixture;
use Illuminate\Database\Query\Builder;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../../Fixtures/AgenToolsChatom/ContractDoubles.php';
pest()->group('committed-baseline');

beforeEach(function (): void {
    if (! class_exists(IntakeRepository::class) || getenv('DB_CONNECTION') !== 'pgsql') {
        test()->markTestSkipped('Requires explicit AgenTools platform source bootstrap and isolated PostgreSQL.');
    }
    require_once __DIR__.'/../../Fixtures/AgenToolsChatom/PlatformIntakeFixture.php';
    $this->platform = new PlatformIntakeFixture(PlatformIntakeFixture::connect(), 'ai_'.bin2hex(random_bytes(12)));
    $this->platform->pdo->exec('create schema "'.$this->platform->schema.'"');
    (new Migrator($this->platform->pdo, $this->platform->schema))->migrate();
    $this->platform->bind();
    app()->instance('chatom.plugins', [...Plugins::registered(app()), TranscriptPlugin::class]);
    app()->register(TranscriptServiceProvider::class);
    app()->instance(AssistantDirectory::class, new OwnerContractsDouble);
    app()->instance(IncomingSelection::class, new class implements IncomingSelection
    {
        public function targets(SpaceId $origin, MessageSnapshot $message): array
        {
            return [new IncomingTarget(OwnerContractsDouble::ASSISTANT, 'policy-v1')];
        }
    });
    ChatomConfig::override(['chatom.actors.providers' => [HumanProvider::class, AssistantProvider::class], 'chatom.drivers.broadcast' => 'null']);
    app()->instance(TenantContext::class, new class implements TenantContext
    {
        public function current(): ?TenantKey
        {
            return TenantKey::from('tenant-a');
        }
    });
    app()->instance(IncomingInbox::class, $this->platform->inbox());
    \Chatom\Tests\Fixtures\AgenToolsChatom\migrateLifecycleForTests();
    $this->human = ActorRef::of('user', '00000000-0000-4000-8000-000000000001');
    $this->channel = Channel::query()->create(['type' => 'team', 'created_by_type' => 'user', 'created_by_id' => $this->human->id]);
    foreach ([$this->human, ActorRef::of('agentools', OwnerContractsDouble::ASSISTANT)] as $actor) {
        ChannelMember::query()->create(['channel_id' => $this->channel->getKey(), 'actor_type' => $actor->type, 'actor_id' => $actor->id,
            'channel_role' => 'member', 'joined_at' => now(), 'notifications' => true]);
    }
    app(AgentRouteGuard::class)->assign(OwnerContractsDouble::ASSISTANT, $this->channel->getKey(), AgentRouteGuard::ROUTE_OUTBOX, SpaceId::from('default'));
    app(Messages::class)->send(SendMessage::text(ChannelId::from($this->channel->getKey()), $this->human, 'OWNER-PRIVATE-TRANSCRIPT'));
    $this->input = IncomingInput::fromArray(json_decode(platformInputRow()->value('payload'), true, flags: JSON_THROW_ON_ERROR));
});

afterEach(function (): void {
    if (isset($this->platform)) {
        $this->platform->pdo->exec('drop schema "'.$this->platform->schema.'" cascade');
    }
});

function platformInputRow(): Builder
{
    return app(DeliveryLeases::class)->rows(SpaceId::from('default'))->where('consumer_key', IncomingConsumer::KEY);
}

function platformRelay(): void
{
    platformInputRow()->where('status', 'pending')->update(['available_at' => '2000-01-01 00:00:00']);
    test()->artisan('chatom:relay', ['--expect-tenant' => 'tenant-a', '--limit' => 100])->assertExitCode(0);
}

function platformOneAcceptance(): void
{
    foreach (['inbox', 'turns', 'runs', 'outbox'] as $table) {
        expect(test()->platform->count($table))->toBe(1, $table);
    }
}

it('relays a real Chatom commit into the real owner intake without transcript copies', function (): void {
    platformRelay();
    expect(platformInputRow()->value('status'))->toBe('succeeded');
    platformOneAcceptance();
    $checkpoint = $this->platform->environment->db->execute('select checkpoint::text from '.$this->platform->environment->db->table('runs'))->fetchColumn();
    expect($checkpoint)->not->toContain('OWNER-PRIVATE-TRANSCRIPT');
    $receipt = $this->platform->inbox()->accept($this->input);
    expect($receipt->key)->toBe($this->input->key())->and($receipt->hash)->toBe($this->input->hash());
    platformOneAcceptance();
});

it('recovers an owner commit followed by process death before acknowledgement', function (): void {
    $bootstrap = (string) getenv('CHATOM_PLATFORM_BOOTSTRAP');
    expect(is_file($bootstrap))->toBeTrue();
    $stream = new InputStream;
    $worker = new Process([PHP_BINARY, __DIR__.'/../../Fixtures/AgenToolsChatom/platform-intake-worker.php',
        $bootstrap, $this->platform->schema, json_encode($this->input->toArray(), JSON_THROW_ON_ERROR), 'crash']);
    $worker->setInput($stream);
    $worker->start();
    $worker->waitUntil(static fn (string $type, string $output): bool => str_contains($output, '"ready":true'));
    $stream->write("go\n");
    $stream->close();
    $worker->wait();
    expect($worker->getExitCode())->toBe(73, $worker->getErrorOutput());
    platformOneAcceptance();
    $fresh = new PlatformIntakeFixture(PlatformIntakeFixture::connect(), $this->platform->schema);
    expect($fresh->pdo->query('select pg_backend_pid()')->fetchColumn())->not->toBe($this->platform->pdo->query('select pg_backend_pid()')->fetchColumn());
    $before = $fresh->inbox()->accept($this->input);
    platformRelay();
    expect(platformInputRow()->value('status'))->toBe('succeeded')
        ->and($this->platform->inbox()->accept($this->input))->toEqual($before);
    platformOneAcceptance();
});

it('keeps owner identity reserved when the same source envelope changes', function (): void {
    $first = $this->platform->inbox()->accept($this->input);
    $data = $this->input->toArray();
    $data['revision']++;
    expect(fn () => $this->platform->inbox()->accept(IncomingInput::fromArray($data)))
        ->toThrow(BridgeFailure::class, 'INPUT_PAYLOAD_CONFLICT');
    expect($this->platform->inbox()->accept($this->input))->toEqual($first);
    platformOneAcceptance();
});

it('serializes duplicate intake from two independent owner backends', function (): void {
    $schema = $this->platform->schema;
    $this->platform->pdo->exec('create function "'.$schema.'".intake_barrier() returns trigger language plpgsql as $$ begin perform pg_advisory_xact_lock(hashtext(TG_TABLE_SCHEMA), 17); return NEW; end $$');
    $this->platform->pdo->exec('create trigger intake_barrier before insert on "'.$schema.'".turns for each row execute function "'.$schema.'".intake_barrier()');
    $this->platform->pdo->query("select pg_advisory_lock(hashtext('".$schema."'), 17)");
    $workers = [];
    $streams = [];

    try {
        foreach ([1, 2] as $index) {
            $streams[$index] = new InputStream;
            $worker = new Process([PHP_BINARY, __DIR__.'/../../Fixtures/AgenToolsChatom/platform-intake-worker.php',
                (string) getenv('CHATOM_PLATFORM_BOOTSTRAP'), $schema, json_encode($this->input->toArray(), JSON_THROW_ON_ERROR)]);
            $workers[$index] = $worker;
            $worker->setInput($streams[$index]);
            $worker->start();
            $worker->waitUntil(static fn (string $type, string $output): bool => str_contains($output, '"ready":true'));
            $streams[$index]->write("go\n");
            $streams[$index]->close();
        }
        $pids = array_map(static fn (Process $worker): int => json_decode(explode("\n", $worker->getOutput())[0], true, flags: JSON_THROW_ON_ERROR)['pid'], $workers);
        expect(count(array_unique($pids)))->toBe(2);
        $deadline = hrtime(true) + 10_000_000_000;
        do {
            foreach ($workers as $worker) {
                if (! $worker->isRunning()) { // Also pumps each asynchronous stdin.
                    throw new RuntimeException('Owner worker exited before the barrier: '.$worker->getErrorOutput());
                }
            }
            $waiting = (int) $this->platform->pdo->query('select count(*) from pg_stat_activity where pid in ('.implode(',', $pids).") and wait_event='advisory'")->fetchColumn();

            if ($waiting === 2) {
                break;
            }
            usleep(1000);
        } while (hrtime(true) < $deadline);
        expect($waiting)->toBe(2, 'Both real backend sessions must wait on the observable barrier.');
    } finally {
        $this->platform->pdo->query("select pg_advisory_unlock(hashtext('".$schema."'), 17)");
        foreach ($workers as $worker) {
            $worker->wait();
        }
    }
    $results = [];
    foreach ($workers as $worker) {
        expect($worker->getExitCode())->toBe(0, $worker->getErrorOutput());
        $results[] = json_decode(explode("\n", trim($worker->getOutput()))[1], true, flags: JSON_THROW_ON_ERROR);
    }
    expect($results[0])->toBe($results[1]);
    platformRelay();
    expect(platformInputRow()->value('status'))->toBe('succeeded');
    platformOneAcceptance();
});

it('rejects mismatched host bindings before owner acceptance', function (string $field, mixed $value): void {
    $data = $this->input->toArray();
    $data[$field] = $value;
    expect(fn () => $this->platform->inbox()->accept(IncomingInput::fromArray($data)))
        ->toThrow(BridgeFailure::class, 'OWNER_INPUT_BINDING_INVALID');
    expect($this->platform->count('inbox'))->toBe(0);
})->with([['tenant', null], ['tenant', 'tenant-b'], ['assistant', 'another-assistant'], ['destination_revision', 'policy-v2']]);

it('rechecks real owner authorization and snapshot revision on replay', function (string $mode): void {
    $this->platform->inbox()->accept($this->input);

    if ($mode === 'revoke') {
        $this->platform->denied = true;
    } else {
        $this->platform->revision = 2;
    }
    expect(fn () => $this->platform->inbox()->accept($this->input))->toThrow(BridgeFailure::class, 'OWNER_INBOX_UNAVAILABLE');
    platformOneAcceptance();
})->with(['revoke', 'snapshot']);

it('rejects an owner payload hash that is not bound to the exact source envelope', function (): void {
    $inbox = new PostgresInbox(new IntakeRepository($this->platform->environment), $this->platform->hasher,
        function (IncomingInput $input): IntakeContext {
            $binding = $this->platform->prepare($input);

            return new IntakeContext($binding->execution, $binding->snapshot, $binding->instance,
                new InputPayload($binding->payload->inputRef,
                    new PayloadHash('sha-256:'.str_repeat('0', 64))));
        });
    expect(fn () => $inbox->accept($this->input))->toThrow(BridgeFailure::class, 'OWNER_INPUT_BINDING_INVALID');
    expect($this->platform->count('inbox'))->toBe(0);
});

it('does not acknowledge Chatom when an owner transaction rolls back', function (): void {
    $schema = $this->platform->schema;
    $this->platform->pdo->exec('create function "'.$schema.'".fail_intake() returns trigger language plpgsql as $$ begin raise exception \'PRIVATE-OWNER-ERROR\'; end $$');
    $this->platform->pdo->exec('create trigger fail_intake after insert on "'.$schema.'".inbox for each row execute function "'.$schema.'".fail_intake()');
    platformRelay();
    expect(platformInputRow()->value('status'))->toBe('pending');
    foreach (['inbox', 'turns', 'runs', 'outbox'] as $table) {
        expect($this->platform->count($table))->toBe(0);
    }
    expect(platformInputRow()->value('last_error_code'))->not->toContain('PRIVATE-OWNER-ERROR');
    $this->platform->pdo->exec('drop trigger fail_intake on "'.$schema.'".inbox');
    platformRelay();
    expect(platformInputRow()->value('status'))->toBe('succeeded');
    platformOneAcceptance();
});
