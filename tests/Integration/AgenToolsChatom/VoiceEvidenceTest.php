<?php

declare(strict_types=1);

use AgenTools\Chatom\AssistantProvider;
use AgenTools\Chatom\Bridge\AgentRouteGuard;
use AgenTools\Chatom\Bridge\BridgeAccess;
use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Bridge\IncomingConsumer;
use AgenTools\Chatom\Bridge\OutgoingDelivery;
use AgenTools\Chatom\Contracts\AssistantDirectory;
use AgenTools\Chatom\Contracts\IncomingInbox;
use AgenTools\Chatom\Contracts\IncomingSelection;
use AgenTools\Chatom\Contracts\OwnerDeliveryGate;
use AgenTools\Chatom\Contracts\OwnerVisibility;
use AgenTools\Chatom\Contracts\ResponseAuthority;
use AgenTools\Chatom\Data\DeliveryIntent;
use AgenTools\Chatom\Data\IncomingInput;
use AgenTools\Chatom\Data\ResponseIdentity;
use AgenTools\Chatom\TranscriptNodes;
use AgenTools\Chatom\TranscriptPlugin;
use AgenTools\Chatom\TranscriptServiceProvider;
use AgenTools\Chatom\Voice\DeliveryEvidence;
use AgenTools\Chatom\Voice\EvidenceForwarder;
use AgenTools\Chatom\Voice\FinalTranscript;
use AgenTools\Chatom\Voice\FinalTranscriptWriter;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\DeleteMessage;
use Chatom\Messages\Data\EditMessage;
use Chatom\Messages\Data\MessageHistory;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\OutboxWriter;
use Chatom\Plugins\Plugins;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Tests\Fixtures\AgenToolsChatom\BridgeOwnerContractDouble;
use Chatom\Tests\Fixtures\AgenToolsChatom\ExternalEvidenceContractDouble;
use Chatom\Tests\Fixtures\AgenToolsChatom\HumanProvider;
use Chatom\Tests\Fixtures\AgenToolsChatom\OwnerContractsDouble;
use Illuminate\Database\Query\Builder;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../../Fixtures/AgenToolsChatom/BridgeContractDoubles.php';
pest()->group('committed-baseline');

beforeEach(function (): void {
    // Testbench already booted core: declare the candidate, then rebuild with ChatomConfig below.
    app()->instance('chatom.plugins', [...Plugins::registered(app()), TranscriptPlugin::class]);
    app()->register(TranscriptServiceProvider::class);
    $this->bridge = new BridgeOwnerContractDouble;
    $this->bridge->targets = [OwnerContractsDouble::ASSISTANT];
    $this->owners = new OwnerContractsDouble;
    foreach ([IncomingSelection::class, IncomingInbox::class, OwnerDeliveryGate::class] as $contract) {
        app()->instance($contract, $this->bridge);
    }
    foreach ([AssistantDirectory::class, OwnerVisibility::class, ResponseAuthority::class] as $contract) {
        app()->instance($contract, $this->owners);
    }
    $this->tenantContext = new class implements TenantContext
    {
        public ?string $tenant = null;

        public function current(): ?TenantKey
        {
            return $this->tenant === null ? null : TenantKey::from($this->tenant);
        }
    };
    ChatomConfig::override(['chatom.actors.providers' => [HumanProvider::class, AssistantProvider::class], 'chatom.drivers.broadcast' => 'null']);
    app()->instance(TenantContext::class, $this->tenantContext);
    \Chatom\Tests\Fixtures\AgenToolsChatom\migrateLifecycleForTests();
    $this->human = ActorRef::of('user', '00000000-0000-4000-8000-000000000001');
    $this->assistant = ActorRef::of('agentools', OwnerContractsDouble::ASSISTANT);
    $this->channel = Channel::query()->create(['type' => 'team', 'created_by_type' => 'user', 'created_by_id' => $this->human->id]);
    foreach ([$this->human, $this->assistant] as $actor) {
        ChannelMember::query()->create(['channel_id' => $this->channel->getKey(), 'actor_type' => $actor->type, 'actor_id' => $actor->id,
            'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true]);
    }
    app(AgentRouteGuard::class)->assign(OwnerContractsDouble::ASSISTANT, $this->channel->getKey(), AgentRouteGuard::ROUTE_OUTBOX, SpaceId::from('default'));
});

function i5Space(): SpaceId
{
    return SpaceId::from('default');
}
function i5Channel(): ChannelId
{
    return ChannelId::from(test()->channel->getKey());
}
function i5Rows(): Builder
{
    return app(DeliveryLeases::class)->rows(i5Space())->where('consumer_key', IncomingConsumer::KEY);
}
function i5Send(string $body = 'INPUT-PRIVATE-SENTINEL'): MessageView
{
    return app(Messages::class)->send(SendMessage::text(i5Channel(), test()->human, $body))->message;
}
function i5Input(): IncomingInput
{
    return IncomingInput::fromArray(json_decode(i5Rows()->value('payload'), true, flags: JSON_THROW_ON_ERROR));
}
function i5Due(): void
{
    i5Rows()->where('status', 'pending')->update(['available_at' => '2000-01-01 00:00:00']);
}
function i5Relay(): void
{
    test()->artisan('chatom:relay', ['--central' => true, '--limit' => 100])->assertSuccessful();
}
function i5Intent(?IncomingInput $input = null, string $body = 'Persisted visible response', int $version = 1, ?string $previous = null, string $state = 'final'): DeliveryIntent
{
    $input ??= i5Input();
    $response = ResponseIdentity::fromArray(['assistant_ref' => OwnerContractsDouble::ASSISTANT, 'session_ref' => 'session-private',
        'turn_ref' => 'turn-1', 'response_version' => $version, 'state' => $state,
        'supersedes' => $previous === null ? null : ['owner' => 'chatom', 'id' => $previous, 'channel_id' => i5Channel()->value]]);
    $content = new MessageDocument(1, [...MessageDocument::fromPlainText($body)->content, TranscriptNodes::response($response, 'response')]);
    $intent = new DeliveryIntent(null, i5Space(), i5Channel(), 'response-'.$version, $response, $content, $input, 'policy-v1');
    test()->owners->attest(i5Space(), i5Channel(), test()->assistant, $response, $content);

    return $intent;
}
function i5StageEvent(string $family, string $event, string $message, int $revision): void
{
    app(OutboxWriter::class)->stage(app(SpaceDefinitions::class)->get(i5Space()), $family, $event,
        ['id' => $message, 'channel_id' => i5Channel()->value, '__resource_revision' => $revision], i5Channel()->value);
}

require_once __DIR__.'/../../Fixtures/AgenToolsChatom/ExternalEvidenceContractDouble.php';

function i5Evidence(DeliveryIntent $intent, array $displayed = [], array $played = [], bool $interrupted = false,
    string $revision = 'r1', string $media = 'media-1', string $basis = 'owner-confirmed'): DeliveryEvidence
{
    return new DeliveryEvidence($intent->key(), $intent->hash(), $media, $revision,
        ['p1', 'p2', 'p3'], $displayed, $played, $interrupted, $basis);
}
function i5Forwarder(object $test): EvidenceForwarder
{
    return new EvidenceForwarder($test->evidence, $test->evidence, $test->bridge,
        app(BridgeAccess::class));
}

it('commits one stabilized final across reconnect and rejects changed text with the same utterance', function (): void {
    // Interim is deliberately absent from the adapter API and canonical persistence.
    expect(Message::query()->count())->toBe(0);
    $final = new FinalTranscript(null, i5Space(), i5Channel(), $this->human, 'sess-1', 'utterance-1', 'Final words');
    $writer = app(FinalTranscriptWriter::class);
    $first = $writer->write($final);
    $replay = $writer->write(new FinalTranscript(null, i5Space(), i5Channel(), $this->human, 'sess-1', 'utterance-1', 'Final words'));
    expect($replay->message->id)->toEqual($first->message->id)->and($replay->receipt)->toBe(ReceiptCode::Replayed)
        ->and(Message::query()->count())->toBe(1)->and(i5Rows()->count())->toBe(1);
    expect(fn () => $writer->write(new FinalTranscript(null, i5Space(), i5Channel(), $this->human, 'sess-1', 'utterance-1', 'Changed words')))
        ->toThrow(ReceiptConflictException::class);
    i5Relay();
    expect($this->bridge->inputs)->toHaveCount(1)->and(i5Rows()->value('status'))->toBe('succeeded');
    $this->tenantContext->tenant = 'B';
    expect(fn () => $writer->write($final))->toThrow(BridgeFailure::class, 'BRIDGE_SCOPE_CHANGED');
});

it('keeps generated displayed played and interrupted semantics independent', function (array $displayed, array $played, bool $interrupted, string $basis): void {
    i5Send();
    $intent = i5Intent(state: $interrupted ? 'interrupted' : 'final');
    $this->bridge->store($intent);
    $evidence = i5Evidence($intent, $displayed, $played, $interrupted, basis: $basis);
    $this->evidence = new ExternalEvidenceContractDouble;
    $this->evidence->attested[$evidence->hash()] = true;
    i5Forwarder($this)->forward($intent, $evidence, 'fence-1');
    expect($evidence->unknownVoice())->toBe(array_values(array_diff(['p1', 'p2', 'p3'], $played)))
        ->and($evidence->displayed)->toBe($displayed)->and($evidence->played)->toBe($played)
        ->and(Message::query()->count())->toBe(1); // Evidence never creates another transcript message.
})->with([
    'generated only' => [[], [], false, 'unknown'],
    'display only' => [['p1', 'p2', 'p3'], [], false, 'unknown'],
    'played only owner explicit proof' => [[], ['p2'], false, 'owner-confirmed'],
    'interrupt before display and ack' => [[], [], true, 'unknown'],
    'interrupt after display before ack' => [['p1', 'p2'], [], true, 'unknown'],
    'interrupt after ack before display' => [[], ['p1'], true, 'owner-confirmed'],
    'interrupt after display and ack' => [['p1', 'p2', 'p3'], ['p1'], true, 'owner-confirmed'],
    'missing prefix receipt' => [['p3'], ['p3'], true, 'owner-confirmed'],
    'server estimate remains unknown' => [[], [], true, 'server-estimate'],
]);

it('deduplicates synthetic receipts and lost ACK without inferring a prefix or changing canonical history', function (): void {
    i5Send();
    $intent = i5Intent(state: 'interrupted');
    $this->bridge->store($intent);
    $this->bridge->attempt(app(OutgoingDelivery::class), $intent, loseAck: true);
    $this->evidence = new ExternalEvidenceContractDouble;
    $late = i5Evidence($intent, ['p1', 'p2', 'p3'], ['p3'], true, 'r2');
    $early = i5Evidence($intent, [], ['p1'], false, 'r1');
    foreach ([$late, $early] as $evidence) {
        $this->evidence->attested[$evidence->hash()] = true;
    }
    $this->evidence->loseAck = true;
    expect(fn () => i5Forwarder($this)->forward($intent, $late, 'fence-1'))->toThrow(BridgeFailure::class, 'EVIDENCE_UNKNOWN');
    $this->evidence->loseAck = false;
    foreach ([$late, $early, $late, $early] as $evidence) {
        i5Forwarder($this)->forward($intent, $evidence, 'fence-1');
    }
    expect($this->evidence->played[$intent->key()]['media-1'])->toBe(['p3' => true, 'p1' => true])
        ->and($this->evidence->accepted)->toHaveCount(2);
    $before = ChannelMember::query()->get()->toArray();
    $receipt = $this->bridge->attempt(app(OutgoingDelivery::class), $intent);
    expect($receipt->receipt)->toBe(ReceiptCode::Replayed)->and(Message::query()->count())->toBe(2)
        ->and(ChannelMember::query()->get()->toArray())->toBe($before);
});

it('rejects unbound evidence and never upgrades server estimates into confirmed played portions', function (string $case): void {
    i5Send();
    $intent = i5Intent();
    $this->bridge->store($intent);
    $this->evidence = new ExternalEvidenceContractDouble;
    $evidence = i5Evidence($intent, [], ['p1']);
    $this->evidence->attested[$evidence->hash()] = true;

    if ($case === 'media') {
        $evidence = i5Evidence($intent, [], ['p1'], media: 'other-media');
    } elseif ($case === 'version') {
        $intent = i5Intent(version: 2, previous: i5Input()->source->id);
    } else {
        expect(fn () => i5Evidence($intent, [], ['p1'], basis: 'server-estimate'))->toThrow(BridgeFailure::class);

        return;
    }
    expect(fn () => i5Forwarder($this)->forward($intent, $evidence, 'fence-1'))->toThrow(BridgeFailure::class);
    expect($this->evidence->accepted)->toBe([]);
})->with(['media', 'version', 'estimate']);

it('fences stale evidence before disclosure while retaining previously accepted delivery facts', function (string $cause): void {
    $source = i5Send();
    $intent = i5Intent();
    $this->bridge->store($intent);
    $this->evidence = new ExternalEvidenceContractDouble;
    $evidence = i5Evidence($intent, ['p1'], ['p1']);
    $this->evidence->attested[$evidence->hash()] = true;
    i5Forwarder($this)->forward($intent, $evidence, 'fence-1');
    $before = $this->evidence->accepted;
    match ($cause) {
        'edit' => app(Messages::class)->edit(new EditMessage($source->id, $this->human, MessageDocument::fromPlainText('edited'), expectedRevision: 1)),
        'delete' => app(Messages::class)->delete(new DeleteMessage($source->id, $this->human, DeleteScope::Everyone, 1)),
        'purge' => app(MessageService::class)->purge(Message::query()->findOrFail($source->id->value)),
        'revision' => Message::query()->whereKey($source->id->value)->update(['revision' => 2]),
        'hidden' => Message::query()->whereKey($source->id->value)->update(['status' => 'hidden']),
        'membership' => ChannelMember::query()->where('actor_type', 'agentools')->update(['left_at' => now()]),
        'tenant' => $this->tenantContext->tenant = 'B',
        'expiry' => $this->bridge->deliveryStates[$intent->key()] = 'expired',
        'fence' => $this->bridge->fences[$intent->key()] = 'new-fence',
        'consumer-close' => $this->evidence->beforeAccept = function (): void {
            $this->evidence->closed = true;
        },
    };
    expect(fn () => i5Forwarder($this)->forward($intent, $evidence, 'fence-1'))->toThrow(BridgeFailure::class);
    expect($this->evidence->accepted)->toBe($before)->and($this->evidence->played[$intent->key()]['media-1'])->toBe(['p1' => true]);

    if ($cause === 'consumer-close') {
        expect(fn () => i5Forwarder($this)->forward($intent, $evidence, 'fence-1'))->toThrow(BridgeFailure::class, 'EVIDENCE_OWNER_REJECTED');
        expect($this->evidence->accepted)->toBe($before);
    }
})->with(['edit', 'delete', 'purge', 'revision', 'hidden', 'membership', 'tenant', 'expiry', 'fence', 'consumer-close']);

it('keeps history cursors stable across an insert on an independent PostgreSQL backend', function (): void {
    $original = [];
    foreach (range(1, 6) as $n) {
        $original[] = i5Send('message '.$n)->id->value;
    }
    $intent = i5Intent();
    $directory = sys_get_temp_dir().'/chatom-i5-page-'.bin2hex(random_bytes(6));
    mkdir($directory, 0700);
    $process = null;

    try {
        file_put_contents($directory.'/intent.json', json_encode(['channel' => i5Channel()->value,
            'response' => $intent->response->toArray(), 'content' => $intent->content->toArray(),
            'input' => $intent->input->toArray()], JSON_THROW_ON_ERROR));
        $process = new Process([PHP_BINARY, __DIR__.'/../../Fixtures/AgenToolsChatom/delivery-worker.php',
            $directory.'/intent.json', $directory.'/start'], getcwd(), timeout: 30);
        $process->start();
        $deadline = microtime(true) + 15;
        do {
            $ready = json_decode(explode("\n", trim($process->getOutput()))[0], true);

            if ($ready['ready'] ?? false) {
                break;
            }

            if (! $process->isRunning()) {
                throw new RuntimeException($process->getErrorOutput());
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        expect($ready['ready'] ?? false)->toBeTrue();
        $pid = app(SpaceTransactions::class)->connection(i5Space())->selectOne('select pg_backend_pid() as pid')->pid;
        expect($ready['pid'])->not->toBe($pid);
        $page = app(Messages::class)->history(new MessageHistory(i5Channel(), limit: 2));
        $seen = array_map(fn ($m) => $m->id->value, $page->items);
        touch($directory.'/start');
        $process->wait();
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
        $lines = explode("\n", trim($process->getOutput()));
        $outcome = json_decode(end($lines), true);
        expect($outcome['status'])->toBe('created');
        while ($page->nextCursor !== null) {
            $page = app(Messages::class)->history(new MessageHistory(i5Channel(), cursor: $page->nextCursor, limit: 2));
            $seen = [...$seen, ...array_map(fn ($m) => $m->id->value, $page->items)];
        }
        expect($seen)->toBe(array_reverse($original))->and(array_unique($seen))->toHaveCount(6);
        $fresh = app(Messages::class)->history(new MessageHistory(i5Channel(), limit: 2));
        expect($fresh->items[0]->id->value)->toBe($outcome['message']);
    } finally {
        if ($process?->isRunning()) {
            $process->stop(0);
        }
        foreach (glob($directory.'/*') as $path) {
            unlink($path);
        }
        rmdir($directory);
    }
})->skip(! TestDatabaseGuard::isPostgresProfile(), TestDatabaseGuard::SQLITE_SKIP_REASON);

it('reserves stabilized transcript client keys for trusted host contributions', function (): void {
    $final = new FinalTranscript(null, i5Space(), i5Channel(), $this->human, 'session-guard', 'utterance-guard', 'Host final');
    $key = $final->command()->clientMessageId;
    expect(fn () => app(Messages::class)->send(SendMessage::text(i5Channel(), $this->human, 'Client forgery')->withClientMessageId($key)))
        ->toThrow(MessageRejectedException::class);
    expect(Message::query()->count())->toBe(0);
    $first = app(FinalTranscriptWriter::class)->write($final);
    expect(app(FinalTranscriptWriter::class)->write($final)->message->id)->toEqual($first->message->id)
        ->and(Message::query()->count())->toBe(1);
});

it('rejects a trusted final contribution moved to another key speaker or body', function (string $tamper): void {
    $final = new FinalTranscript(null, i5Space(), i5Channel(), $this->human, 'session-bind', 'utterance-bind', 'Host final');
    $expected = $final->command();
    $command = new SendMessage($expected->channel, $tamper === 'speaker' ? $this->assistant : $expected->sender,
        $tamper === 'body' ? MessageDocument::fromPlainText('Different text') : $expected->content,
        $expected->space, $tamper === 'key' ? 'ordinary-key' : $expected->clientMessageId, contributions: $expected->contributions);
    expect(fn () => app(Messages::class)->send($command))->toThrow(MessageRejectedException::class);
    expect(Message::query()->count())->toBe(0);
})->with(['key', 'speaker', 'body']);
