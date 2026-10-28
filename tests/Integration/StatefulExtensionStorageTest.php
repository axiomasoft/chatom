<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Diagnostics\Internal\Services\DoctorReportBuilder;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Data\NodeStateKey;
use Chatom\Documents\Data\NodeStateWrite;
use Chatom\Documents\Data\ResolvedExtension;
use Chatom\Documents\Enums\ReferencePolicy;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\NodeDefinition;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Http\Resources\MessageResource;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\MessageExtensionResolver;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Models\Concerns\HasChatomKey;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Testkit\Internal\Services\CounterCodec;
use Chatom\Testkit\Internal\Services\CounterExtension;
use Chatom\Testkit\Internal\Services\CounterExtensionFixture;
use Chatom\Testkit\Internal\Services\CounterStateStore;
use Chatom\Testkit\SchemaFixtures;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Drives the STATEFUL extension tier end-to-end
 * through the in-tests `test.counter` fixture kind (storage:child_table, policy
 * both, payload CounterData, child model CounterExtension/chatom_test_counter_
 * nodes). It proves the write path (PersistExtensionNodeState writes one typed child
 * row keyed by the document node's instanceId, idempotently), the render-only
 * passthrough (inline/attachment kinds write NO row), and the unified read
 * surface (MessageExtensionResolver merges live child-row state over the node
 * snapshot, batch-loaded without N+1).
 *
 * The fixture's child table lives outside the default-space schema RefreshDatabase
 * owns, so install()/uninstall() create and drop it by hand — exactly the
 * SchemaFixturesTest discipline. Runs on the default-space SQLite schema with
 * the Null broadcast driver, mirroring SendExtensionContentTest / SpaceAwareSendTest.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');

    $resolver = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : statefulSender($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return statefulSender($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);

    // Register the test.counter kind into the bound registry AND create its typed
    // child table, so a send carrying a test.counter node validates, attaches a
    // child row, and surfaces in nodes[].
    CounterExtensionFixture::install();
});

afterEach(function (): void {
    CounterExtensionFixture::uninstall();
});

/**
 * Minimal Actor test double — the send pipeline takes a member object.
 */
function statefulSender(string|int $id = '136304e6-b54e-b7f0-ba31-897fcb5d783a'): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(
            private readonly string|int $id,
        ) {}

        public function getChatomId(): string|int
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Sender '.$this->id;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

/**
 * A persisted channel plus an active membership for the sender, so AuthorizeSender
 * lets the send through.
 */
function statefulChannel(Actor $sender): Channel
{
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => (string) $sender->getChatomId(),
    ]);

    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $sender->getChatomId(),
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

function statefulService(): MessageService
{
    return app(MessageService::class);
}

/**
 * A single counter `extension` node wrapped in a full document — the canonical
 * shape PersistExtensionNodeState / the resolver walk.
 *
 * @param  array<string, mixed>  $data
 */
function counterDocument(string $instanceId, array $data, int $version = 1): MessageDocument
{
    return MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            [
                'type' => 'extension',
                'attrs' => [
                    'ext' => CounterExtensionFixture::SLUG,
                    'instanceId' => $instanceId,
                    'version' => $version,
                    'fallbackText' => '[counter]',
                    'data' => $data,
                ],
            ],
        ],
    ]);
}

// ===========================================================================
// 1. child-row write keyed by instanceId
// ===========================================================================

it('writes exactly one child row keyed by the node instanceId, message_id, version and data', function (): void {
    $sender = statefulSender();
    $channel = statefulChannel($sender);

    $message = statefulService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: counterDocument(instanceId: 'cnt-1', data: ['label' => 'Votes', 'count' => 3], version: 1),
    ));

    expect(CounterExtension::query()->count())->toBe(1);

    $row = CounterExtension::query()->firstOrFail();

    expect($row->getAttribute('instance_id'))->toBe('cnt-1')
        ->and((string) $row->getAttribute('message_id'))->toBe((string) $message->getKey())
        ->and($row->getAttribute('version'))->toBe(1)
        ->and($row->chatomSpaceId())->toBe('default')
        ->and($row->getAttribute('data'))->toBeSameJson(['label' => 'Votes', 'count' => 3]);
});

it('writes one row per distinct instanceId carried by the document', function (): void {
    $sender = statefulSender();
    $channel = statefulChannel($sender);

    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'extension', 'attrs' => [
                'ext' => CounterExtensionFixture::SLUG,
                'instanceId' => 'cnt-a',
                'version' => 1,
                'fallbackText' => '[a]',
                'data' => ['label' => 'A', 'count' => 1],
            ]],
            ['type' => 'extension', 'attrs' => [
                'ext' => CounterExtensionFixture::SLUG,
                'instanceId' => 'cnt-b',
                'version' => 1,
                'fallbackText' => '[b]',
                'data' => ['label' => 'B', 'count' => 2],
            ]],
        ],
    ]);

    statefulService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: $document,
    ));

    expect(CounterExtension::query()->count())->toBe(2)
        ->and(CounterExtension::query()->pluck('instance_id')->sort()->values()->all())
        ->toBe(['cnt-a', 'cnt-b']);
});

// ===========================================================================
// 2. idempotent re-send — same client_message_id yields ONE child row
// ===========================================================================

it('keeps exactly one child row across an idempotent re-send (same client_message_id)', function (): void {
    $sender = statefulSender();
    $channel = statefulChannel($sender);

    $send = fn (): Message => statefulService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: counterDocument(instanceId: 'cnt-1', data: ['label' => 'Votes', 'count' => 5]),
        clientMessageId: 'client-xyz',
    ));

    $first = $send();
    $second = $send();

    // The idempotent send path returns the already-stored message, and
    // PersistExtensionNodeState re-writes the same (space, message_id, instance_id) row via
    // updateOrCreate — never a duplicate (mirrors the reaction unique guarantee).
    expect((string) $second->getKey())->toBe((string) $first->getKey())
        ->and(Message::query()->count())->toBe(1)
        ->and(CounterExtension::query()->count())->toBe(1);
});

// ===========================================================================
// 3. render-only nodes (inline link-card, attachment image) write NO child row
// ===========================================================================

it('writes no child row for a render-only inline link-card node', function (): void {
    $sender = statefulSender();
    $channel = statefulChannel($sender);

    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'extension', 'attrs' => [
                'ext' => 'chatom.link-card',
                'instanceId' => 'lc-1',
                'version' => 1,
                'fallbackText' => '[card] chatom.dev',
                'data' => ['url' => 'https://chatom.dev', 'title' => 'Chatom'],
            ]],
        ],
    ]);

    statefulService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: $document,
    ));

    expect(Message::query()->count())->toBe(1)
        ->and(CounterExtension::query()->count())->toBe(0);
});

it('writes no child row for a render-only attachment image node', function (): void {
    $sender = statefulSender();
    $channel = statefulChannel($sender);

    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'extension', 'attrs' => [
                'ext' => 'chatom.image',
                'instanceId' => 'img-1',
                'version' => 1,
                'fallbackText' => '[image]',
                'data' => ['attachmentIndex' => 0, 'alt' => 'a picture'],
            ]],
        ],
    ]);

    statefulService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: $document,
    ));

    expect(Message::query()->count())->toBe(1)
        ->and(CounterExtension::query()->count())->toBe(0);
});

// ===========================================================================
// 4. unified nodes[] read with live child-row state merge
// ===========================================================================

it('surfaces the live child-row state in nodes[], overriding the node snapshot', function (): void {
    $sender = statefulSender();
    $channel = statefulChannel($sender);

    $message = statefulService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: counterDocument(instanceId: 'cnt-1', data: ['label' => 'Votes', 'count' => 0], version: 1),
    ));

    // Simulate a later state change an action handler would make: the
    // child row's tally advances past the node's stale snapshot.
    CounterExtension::query()
        ->where('instance_id', 'cnt-1')
        ->update(['data' => ['label' => 'Votes', 'count' => 42]]);

    $resolved = app(MessageExtensionResolver::class)->resolve(message: $message->fresh());

    expect($resolved)->toHaveCount(1)
        ->and($resolved[0])->toBeInstanceOf(ResolvedExtension::class);

    $entry = $resolved[0]->toArray();

    expect(array_keys($entry))->toBe(['type', 'version', 'instanceId', 'fallbackText', 'data', 'status', 'reason'])
        ->and($entry['type'])->toBe(CounterExtensionFixture::SLUG)
        ->and($entry['version'])->toBe(1)
        ->and($entry['instanceId'])->toBe('cnt-1')
        ->and($entry['fallbackText'])->toBe('[counter]')
        // the LIVE child-row count (42) overrides the node's stale snapshot (0)
        ->and($entry['data'])->toBeSameJson(['label' => 'Votes', 'count' => 42]);
});

it('passes a render-only node through with its own node data and merges only the stateful node', function (): void {
    $sender = statefulSender();
    $channel = statefulChannel($sender);

    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'extension', 'attrs' => [
                'ext' => CounterExtensionFixture::SLUG,
                'instanceId' => 'cnt-1',
                'version' => 1,
                'fallbackText' => '[counter]',
                'data' => ['label' => 'Votes', 'count' => 0],
            ]],
            ['type' => 'extension', 'attrs' => [
                'ext' => 'chatom.link-card',
                'instanceId' => 'lc-1',
                'version' => 1,
                'fallbackText' => '[card]',
                'data' => ['url' => 'https://chatom.dev', 'title' => 'Chatom'],
            ]],
        ],
    ]);

    $message = statefulService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: $document,
    ));

    CounterExtension::query()
        ->where('instance_id', 'cnt-1')
        ->update(['data' => ['label' => 'Votes', 'count' => 7]]);

    $resolved = app(MessageExtensionResolver::class)->resolve(message: $message->fresh());

    $byInstance = collect($resolved)->keyBy(fn (ResolvedExtension $e): string => $e->instanceId);

    expect($resolved)->toHaveCount(2)
        // stateful node carries the merged live state
        ->and($byInstance['cnt-1']->data)->toBeSameJson(['label' => 'Votes', 'count' => 7])
        // render-only node passes its node data through unchanged
        ->and($byInstance['lc-1']->type)->toBe('chatom.link-card')
        ->and($byInstance['lc-1']->data)->toBe(['url' => 'https://chatom.dev', 'title' => 'Chatom']);
});

it('emits the ExtensionResource shape in the message API nodes[]', function (): void {
    $sender = statefulSender('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = statefulChannel($sender);

    $message = statefulService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: counterDocument(instanceId: 'cnt-1', data: ['label' => 'Votes', 'count' => 0]),
    ));

    CounterExtension::query()
        ->where('instance_id', 'cnt-1')
        ->update(['data' => ['label' => 'Votes', 'count' => 9]]);

    $this->getJson(
        route('chatom.messages.index', ['channel' => $channel->getKey()]),
        ['X-Chatom-Actor' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148'],
    )
        ->assertOk()
        ->assertJsonPath('data.0.id', (string) $message->getKey())
        ->assertJsonPath('data.0.nodes.0.type', CounterExtensionFixture::SLUG)
        ->assertJsonPath('data.0.nodes.0.instanceId', 'cnt-1')
        ->assertJsonPath('data.0.nodes.0.version', 1)
        ->assertJsonPath('data.0.nodes.0.fallbackText', '[counter]')
        ->assertJsonPath('data.0.nodes.0.data.count', 9)
        ->assertJsonStructure([
            'data' => [
                ['nodes' => [['type', 'version', 'instanceId', 'fallbackText', 'data']]],
            ],
        ]);
});

// ===========================================================================
// 5. referencePolicy mapping — snapshot / reference / both
// ===========================================================================

it('maps the reference policy onto the persisted child columns', function (string $policy, array $expectedData, ?string $expectedSourceType, ?string $expectedSourceId): void {
    $sender = statefulSender();
    $channel = statefulChannel($sender);

    // A temporary stateful kind on the SAME child table/model as test.counter but
    // with the policy under test (test.counter itself is `both`; we register the
    // snapshot/reference variants directly on the bound registry for this test).
    registerPolicyKind(slug: "test.policy-{$policy}", policy: $policy);

    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'extension', 'attrs' => [
                'ext' => "test.policy-{$policy}",
                'instanceId' => "pol-{$policy}",
                'version' => 1,
                'fallbackText' => '[policy]',
                'data' => ['label' => 'Poll', 'count' => 4],
                'source' => ['type' => 'poll', 'id' => '99'],
            ]],
        ],
    ]);

    statefulService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: $document,
    ));

    $row = CounterExtension::query()->where('instance_id', "pol-{$policy}")->firstOrFail();

    expect($row->getAttribute('data'))->toBeSameJson($expectedData)
        ->and($row->getAttribute('source_type'))->toBe($expectedSourceType)
        ->and($row->getAttribute('source_id'))->toBe($expectedSourceId);
})->with([
    // snapshot — only data, no source pointer
    'snapshot' => ['snapshot', ['label' => 'Poll', 'count' => 4], null, null],
    // reference — source pointer only, data empty
    'reference' => ['reference', [], 'poll', '99'],
    // both — snapshot data AND source pointer
    'both' => ['both', ['label' => 'Poll', 'count' => 4], 'poll', '99'],
]);

/** A document whose single node of the reference policy carries the given source type. */
function sourcedDocument(string $policy, string $type, string $instanceId = 'src-1'): MessageDocument
{
    registerPolicyKind(slug: "test.policy-{$policy}", policy: $policy);

    return MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'extension', 'attrs' => [
                'ext' => "test.policy-{$policy}",
                'instanceId' => $instanceId,
                'version' => 1,
                'fallbackText' => '[policy]',
                'data' => ['label' => 'Poll', 'count' => 4],
                'source' => ['type' => $type, 'id' => '99'],
            ]],
        ],
    ]);
}

it('refuses a class name as the stored source type (D17) and writes nothing', function (string $policy, string $type): void {
    $sender = statefulSender();
    $channel = statefulChannel($sender);

    expect(fn () => statefulService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: sourcedDocument($policy, $type),
    )))->toThrow(ValidationException::class);

    expect(CounterExtension::query()->count())->toBe(0);
})->with([
    'reference fqcn' => ['reference', 'App\\Models\\Poll'],
    'both fqcn' => ['both', 'App\\Models\\Poll'],
    'both uppercase' => ['both', 'Poll'],
    'both leading digit' => ['both', '1poll'],
    'both too long' => ['both', 'a'.str_repeat('b', 64)],
    'both trailing newline' => ['both', "poll\n"],
]);

it('accepts a morph alias and ignores the source of a snapshot node', function (): void {
    $sender = statefulSender();
    $channel = statefulChannel($sender);

    foreach (['poll', 'forum.topic', 'acme:poll_2-x'] as $index => $alias) {
        statefulService()->send(new SendMessageInput(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: '',
            content: sourcedDocument('both', $alias, "alias-{$index}"),
        ));
    }
    statefulService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: sourcedDocument('snapshot', 'App\\Models\\Poll', 'snap-1'),
    ));

    expect(CounterExtension::query()->orderBy('instance_id')->pluck('source_type', 'instance_id')->all())
        ->toBe(['alias-0' => 'poll', 'alias-1' => 'forum.topic', 'alias-2' => 'acme:poll_2-x', 'snap-1' => null]);
});

it('reads a stored class name as it is, keeps it on an unchanged edit and refuses a new one', function (): void {
    $sender = statefulSender();
    $channel = statefulChannel($sender);
    $message = statefulService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: sourcedDocument('both', 'poll'),
    ));
    CounterExtension::query()->where('instance_id', 'src-1')->update(['source_type' => 'App\\Models\\Poll']);
    statefulOwnerPersist(sourcedDocument('both', 'App\\Models\\Poll'), $message);

    expect(CounterExtension::query()->where('instance_id', 'src-1')->value('source_type'))->toBe('App\\Models\\Poll')
        ->and(fn () => statefulOwnerPersist(sourcedDocument('both', 'App\\Models\\Other'), $message))
        ->toThrow(ValidationException::class);

    statefulOwnerPersist(sourcedDocument('both', 'poll'), $message);

    expect(CounterExtension::query()->where('instance_id', 'src-1')->value('source_type'))->toBe('poll');
});

it('lists the stored class names in chatom:doctor without rewriting them', function (): void {
    $sender = statefulSender();
    $channel = statefulChannel($sender);
    statefulService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: sourcedDocument('both', 'poll'),
    ));

    $clean = app(DoctorReportBuilder::class)->build('default');
    CounterExtension::query()->where('instance_id', 'src-1')->update(['source_type' => 'App\\Models\\Poll']);
    $legacy = app(DoctorReportBuilder::class)->build('default');

    expect($clean->slices['chatom.testkit.stored-sources'])->toBe(['legacy_source_types' => 0, 'status' => 'ok'])
        ->and(array_column($clean->findings, 'code'))->not->toContain('DOC-STORED-001')
        ->and($legacy->slices['chatom.testkit.stored-sources'])->toBe(['legacy_source_types' => 1, 'status' => 'legacy'])
        ->and($legacy->slices['DOC-STORED'])->toBe(['legacy_source_types' => 0, 'status' => 'ok'])
        ->and(array_column($legacy->findings, 'code'))->toContain('DOC-STORED-001')
        ->and(CounterExtension::query()->where('instance_id', 'src-1')->value('source_type'))->toBe('App\\Models\\Poll');
});

/**
 * Register a temporary stateful kind sharing test.counter's child model/table but
 * with the given reference policy, directly on the bound registry.
 */
function registerPolicyKind(string $slug, string $policy): void
{
    bindExtensionFixture(NodeDefinition::make($slug)
        ->codec(CounterCodec::class)
        ->stateStore(CounterStateStore::class, 'test_counter')
        ->reference(ReferencePolicy::from($policy)));
}

/** A disposable owner-store transaction tests source preservation without bypassing the production dispatcher. */
function statefulOwnerPersist(MessageDocument $document, Message $message): void
{
    DB::transaction(function () use ($document, $message): void {
        $space = SpaceId::from('default');
        $channel = ChannelId::from($message->channel_id);
        $locks = app(MessageReadLocks::class)->forTransaction($space, [$channel]);
        foreach ($document->extensionNodes() as $attrs) {
            $definition = app(NodeRegistry::class)->get($attrs['ext']);
            app(CounterStateStore::class)->persist(new NodeStateWrite(
                new NodeStateKey($space, MessageId::from($message->getKey()), $attrs['ext'], $attrs['instanceId']),
                $channel, 1, $attrs['data'], $definition->reference, $attrs['source']['type'] ?? null, $attrs['source']['id'] ?? null, $locks,
            ));
        }
    });
}

// ===========================================================================
// 6. space-awareness — the child row lands in the space's table, resolve scoped
// ===========================================================================

it('writes the child row to the prefixed space table and resolves it space-scoped', function (): void {
    $space = (new Space)
        ->id('crm')
        ->tablePrefix('crm_chat')
        ->channelType('messaging')
        ->models([
            'channel' => StatefulCrmChannel::class,
            'member' => StatefulCrmMember::class,
            'message' => StatefulCrmMessage::class,
        ]);

    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, (new Space)->id('default')->channelType('messaging'));
    $registry = spaceRegistryFixture($registry, $space);
    app()->instance(SpaceRegistry::class, $registry);

    $space = $registry->get('crm');
    (new SchemaFixtures)->migrate($space);

    // The crm space's stateful kind writes into its own prefixed child table.
    $crmTable = 'crm_chat_test_counter_extensions';
    CounterExtensionFixture::migrate(space: $space, tableName: $crmTable);
    $counterIndex = static fn (string $table): string => collect(Schema::getIndexes($table))
        ->first(static fn (array $index): bool => $index['unique'] && $index['columns'] === ['message_id', 'node_slug', 'instance_id'])['name'];
    expect($counterIndex($crmTable))->not->toBe($counterIndex((new CounterExtension)->getTable()))
        ->and(strlen($counterIndex($crmTable)))->toBeLessThanOrEqual(63);

    // A per-space child model bound to the crm table, registered as a distinct
    // stateful kind so PersistExtensionNodeState routes its rows there.
    bindExtensionFixture(NodeDefinition::make('test.crm-counter')
        ->codec(CounterCodec::class)
        ->stateStore(CounterStateStore::class, 'test_counter')
        ->reference(ReferencePolicy::Both));

    $sender = statefulSender('eb7dd81b-c817-047f-0a97-6e6b3b1db5ff');

    $channel = StatefulCrmChannel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => (string) $sender->getChatomId(),
    ]);

    StatefulCrmMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $sender->getChatomId(),
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    $message = statefulService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: MessageDocument::fromArray([
            'type' => 'doc',
            'content' => [
                ['type' => 'extension', 'attrs' => [
                    'ext' => 'test.crm-counter',
                    'instanceId' => 'crm-1',
                    'version' => 1,
                    'fallbackText' => '[crm]',
                    'data' => ['label' => 'CRM', 'count' => 0],
                ]],
            ],
        ]),
        space: 'crm',
    ));

    try {
        // The row physically lives in the prefixed child table...
        expect(StatefulCrmCounterExtension::query()->count())->toBe(1)
            ->and(StatefulCrmCounterExtension::query()->firstOrFail()->chatomSpaceId())->toBe('crm')
            // ...and NOT in the shared default-space child table.
            ->and(CounterExtension::query()->count())->toBe(0);

        StatefulCrmCounterExtension::query()
            ->where('instance_id', 'crm-1')
            ->update(['data' => ['label' => 'CRM', 'count' => 11]]);

        // The space-scoped batch resolve surfaces the prefixed table's live state.
        $resolved = app(MessageExtensionResolver::class)->resolveMany(
            messages: [$message->fresh()],
            space: 'crm',
        );

        $entries = $resolved[(string) $message->getKey()] ?? [];

        expect($entries)->toHaveCount(1)
            ->and($entries[0]->instanceId)->toBe('crm-1')
            ->and($entries[0]->data)->toBeSameJson(['label' => 'CRM', 'count' => 11]);
    } finally {
        Schema::dropIfExists($crmTable);
        (new SchemaFixtures)->rollback($space);
    }
});

// ===========================================================================
// 6b. read-resolver fallback — a standalone MessageResource resolves
//     nodes[] space-scoped from the message's OWN space, NOT message_id alone
// ===========================================================================

it('resolves nodes[] space-scoped from the message when no batch is stashed', function (): void {
    $sender = statefulSender();
    $channel = statefulChannel($sender);

    // A default-space message carrying a stateful counter node — its child row is
    // written to the shared default table owned by the default space.
    $message = statefulService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: counterDocument(instanceId: 'cnt-1', data: ['label' => 'Votes', 'count' => 3], version: 1),
    ));

    // The message's own child row holds count = 3 in the default table.
    CounterExtension::query()
        ->where('instance_id', 'cnt-1')
        ->update(['data' => ['label' => 'Votes', 'count' => 3]]);

    // Physical storage has one row per message/node pair; a second row cannot spoof an owner.
    // The savepoint keeps PostgreSQL's test transaction usable after the constraint violation.
    expect(fn () => DB::transaction(fn () => CounterExtension::query()->create([
        'message_id' => (string) $message->getKey(),
        'instance_id' => 'cnt-1',
        'version' => 1,
        'data' => ['label' => 'Votes', 'count' => 999],
    ])))->toThrow(UniqueConstraintViolationException::class);

    // Build the view through its mapper — the standalone/nested
    // path that falls back to a per-message resolve through the container resolver.
    // response()->getData(true) fully serializes the nested ExtensionResource
    // collection to arrays (under the default `data` wrapper), mirroring the API.
    $payload = MessageResource::make(app(MessageViewMapper::class)->map($message->fresh(), app(ScopeResolver::class)->spaceFromModel($message)))
        ->response(Request::create('/'))
        ->getData(assoc: true)['data'];

    expect($payload['nodes'])->toHaveCount(1)
        ->and($payload['nodes'][0]['instanceId'])->toBe('cnt-1')
        // the message's OWN space row (count 3) — NOT the cross-space row (count 999)
        ->and($payload['nodes'][0]['data'])->toBeSameJson(['label' => 'Votes', 'count' => 3]);
});

// ===========================================================================
// 7. N+1 guard — a LIST resolve issues ONE extra query per stateful kind
// ===========================================================================

it('batch-resolves a message list with one child-row query per stateful kind (no N+1)', function (): void {
    $sender = statefulSender();
    $channel = statefulChannel($sender);

    // Three messages, each carrying a stateful counter node.
    $messages = [];

    foreach (['m1', 'm2', 'm3'] as $i => $tag) {
        $messages[] = statefulService()->send(new SendMessageInput(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: '',
            content: counterDocument(instanceId: "cnt-{$tag}", data: ['label' => $tag, 'count' => $i]),
        ));
    }

    expect(CounterExtension::query()->count())->toBe(3);

    $queries = [];

    DB::listen(function ($query) use (&$queries): void {
        if (str_contains($query->sql, (new CounterExtension)->getTable())) {
            $queries[] = $query->sql;
        }
    });

    $resolved = app(MessageExtensionResolver::class)->resolveMany(messages: $messages);

    // Exactly ONE query against the child table for all three messages — resolveMany
    // batches a single whereIn over message_ids, not one per node.
    expect($queries)->toHaveCount(1)
        ->and($resolved)->toHaveCount(3);

    // Every message still resolves its own merged counter instance.
    foreach ($messages as $message) {
        $entries = $resolved[(string) $message->getKey()] ?? [];

        expect($entries)->toHaveCount(1);
    }
});

// ===========================================================================
// per-space fixtures (mirror SpaceAwareSendTest)
// ===========================================================================

class StatefulCrmChannel extends Channel
{
    use HasChatomSpace;

    protected string $chatomSpace = 'crm';

    protected string $chatomEntity = 'channels';
}

class StatefulCrmMember extends ChannelMember
{
    use HasChatomSpace;

    protected string $chatomSpace = 'crm';

    protected string $chatomEntity = 'members';
}

class StatefulCrmMessage extends Message
{
    use HasChatomSpace;

    protected string $chatomSpace = 'crm';

    protected string $chatomEntity = 'messages';
}

/**
 * The crm space's per-space stateful-extension child model, bound to the prefixed
 * table — the per-space sibling a real stateful kind ships per space (mirrors the
 * CounterExtension fixture shape; the fixture model is final, so this is a parallel
 * thin model, not a subclass).
 */
class StatefulCrmCounterExtension extends Model
{
    use HasChatomKey;

    protected $table = 'crm_chat_test_counter_extensions';

    protected string $chatomSpace = 'crm';

    protected $guarded = [];

    public function getTable(): string
    {
        return $this->table;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'data' => 'array',
        ];
    }
}
