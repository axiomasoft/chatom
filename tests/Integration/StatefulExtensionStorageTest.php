<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Chatable;
use Chatom\Actors\Contracts\UserResolver;
use Chatom\Channels\Models\Channel;
use Chatom\Documents\ChatomDocument;
use Chatom\Documents\Data\ExtensionTypeDefinition;
use Chatom\Documents\Data\ResolvedExtension;
use Chatom\Documents\ExtensionRegistry;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Data\SendMessageData;
use Chatom\Messages\Http\Resources\MessageResource;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\MessageExtensionResolver;
use Chatom\Messages\Models\Message;
use Chatom\Schema\PanelTablesBuilder;
use Chatom\Spaces\Models\Concerns\HasChatomPanel;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelRegistry;
use Chatom\Support\Models\Concerns\HasChatomKey;
use Chatom\Testkit\Fixtures\Extensions\CounterData;
use Chatom\Testkit\Fixtures\Extensions\CounterExtension;
use Chatom\Testkit\Fixtures\Extensions\CounterExtensionFixture;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Drives the STATEFUL extension tier end-to-end (Slice 4, Part A2/A3/A4/A6)
 * through the in-tests `test.counter` fixture kind (storage:child_table, policy
 * both, payload CounterData, child model CounterExtension/chatom_test_counter_
 * extensions). It proves the write path (AttachExtensions writes one typed child
 * row keyed by the document node's instanceId, idempotently), the render-only
 * passthrough (inline/attachment kinds write NO row), and the unified read
 * surface (MessageExtensionResolver merges live child-row state over the node
 * snapshot, batch-loaded without N+1).
 *
 * The fixture's child table lives outside the default-panel schema RefreshDatabase
 * owns, so install()/uninstall() create and drop it by hand — exactly the
 * PanelTablesBuilderTest discipline. Runs on the default-panel SQLite schema with
 * the Null broadcast driver, mirroring SendExtensionContentTest / PanelAwareSendTest.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('chatom.drivers.broadcast', 'null');

    $resolver = new class implements UserResolver
    {
        public function resolveFromRequest(Request $request): ?Chatable
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : statefulSender($id);
        }

        public function resolveById(string|int $id): ?Chatable
        {
            return statefulSender($id);
        }
    };

    config()->set('chatom.user.resolver', $resolver::class);
    app()->instance($resolver::class, $resolver);

    // Register the test.counter kind into the bound registry AND create its typed
    // child table, so a send carrying a test.counter node validates, attaches a
    // child row, and surfaces in extensions[].
    CounterExtensionFixture::install();
});

afterEach(function (): void {
    CounterExtensionFixture::uninstall();
});

/**
 * Minimal Chatable test double — the send pipeline takes a participant object.
 */
function statefulSender(string|int $id = '136304e6-b54e-b7f0-ba31-897fcb5d783a'): Chatable
{
    return new class($id) implements Chatable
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
function statefulChannel(Chatable $sender): Channel
{
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by' => (string) $sender->getChatomId(),
    ]);

    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'user_id' => $sender->getChatomId(),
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
 * shape AttachExtensions / the resolver walk.
 *
 * @param  array<string, mixed>  $data
 */
function counterDocument(string $instanceId, array $data, int $version = 1): ChatomDocument
{
    return ChatomDocument::fromArray([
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

    $message = statefulService()->send(new SendMessageData(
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
        ->and($row->getAttribute('panel'))->toBe('default')
        ->and($row->getAttribute('data'))->toBe(['label' => 'Votes', 'count' => 3]);
});

it('writes one row per distinct instanceId carried by the document', function (): void {
    $sender = statefulSender();
    $channel = statefulChannel($sender);

    $document = ChatomDocument::fromArray([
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

    statefulService()->send(new SendMessageData(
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

    $send = fn (): Message => statefulService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: counterDocument(instanceId: 'cnt-1', data: ['label' => 'Votes', 'count' => 5]),
        clientMessageId: 'client-xyz',
    ));

    $first = $send();
    $second = $send();

    // The idempotent send path returns the already-stored message, and
    // AttachExtensions re-writes the same (panel, message_id, instance_id) row via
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

    $document = ChatomDocument::fromArray([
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

    statefulService()->send(new SendMessageData(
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

    $document = ChatomDocument::fromArray([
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

    statefulService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: $document,
    ));

    expect(Message::query()->count())->toBe(1)
        ->and(CounterExtension::query()->count())->toBe(0);
});

// ===========================================================================
// 4. unified extensions[] read with live child-row state merge
// ===========================================================================

it('surfaces the live child-row state in extensions[], overriding the node snapshot', function (): void {
    $sender = statefulSender();
    $channel = statefulChannel($sender);

    $message = statefulService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: counterDocument(instanceId: 'cnt-1', data: ['label' => 'Votes', 'count' => 0], version: 1),
    ));

    // Simulate a later state change an action handler would make in Slice 6: the
    // child row's tally advances past the node's stale snapshot.
    CounterExtension::query()
        ->where('instance_id', 'cnt-1')
        ->update(['data' => ['label' => 'Votes', 'count' => 42]]);

    $resolved = app(MessageExtensionResolver::class)->resolve(message: $message->fresh());

    expect($resolved)->toHaveCount(1)
        ->and($resolved[0])->toBeInstanceOf(ResolvedExtension::class);

    $entry = $resolved[0]->toArray();

    expect(array_keys($entry))->toBe(['type', 'version', 'instanceId', 'fallbackText', 'data'])
        ->and($entry['type'])->toBe(CounterExtensionFixture::SLUG)
        ->and($entry['version'])->toBe(1)
        ->and($entry['instanceId'])->toBe('cnt-1')
        ->and($entry['fallbackText'])->toBe('[counter]')
        // the LIVE child-row count (42) overrides the node's stale snapshot (0)
        ->and($entry['data'])->toBe(['label' => 'Votes', 'count' => 42]);
});

it('passes a render-only node through with its own node data and merges only the stateful node', function (): void {
    $sender = statefulSender();
    $channel = statefulChannel($sender);

    $document = ChatomDocument::fromArray([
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

    $message = statefulService()->send(new SendMessageData(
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
        ->and($byInstance['cnt-1']->data)->toBe(['label' => 'Votes', 'count' => 7])
        // render-only node passes its node data through unchanged
        ->and($byInstance['lc-1']->type)->toBe('chatom.link-card')
        ->and($byInstance['lc-1']->data)->toBe(['url' => 'https://chatom.dev', 'title' => 'Chatom']);
});

it('emits the ExtensionResource shape in the message API extensions[]', function (): void {
    $sender = statefulSender('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = statefulChannel($sender);

    $message = statefulService()->send(new SendMessageData(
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
        ->assertJsonPath('data.0.extensions.0.type', CounterExtensionFixture::SLUG)
        ->assertJsonPath('data.0.extensions.0.instanceId', 'cnt-1')
        ->assertJsonPath('data.0.extensions.0.version', 1)
        ->assertJsonPath('data.0.extensions.0.fallbackText', '[counter]')
        ->assertJsonPath('data.0.extensions.0.data.count', 9)
        ->assertJsonStructure([
            'data' => [
                ['extensions' => [['type', 'version', 'instanceId', 'fallbackText', 'data']]],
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

    $document = ChatomDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'extension', 'attrs' => [
                'ext' => "test.policy-{$policy}",
                'instanceId' => "pol-{$policy}",
                'version' => 1,
                'fallbackText' => '[policy]',
                'data' => ['label' => 'Poll', 'count' => 4],
                'source' => ['type' => 'App\\Models\\Poll', 'id' => '99'],
            ]],
        ],
    ]);

    statefulService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: $document,
    ));

    $row = CounterExtension::query()->where('instance_id', "pol-{$policy}")->firstOrFail();

    expect($row->getAttribute('data'))->toBe($expectedData)
        ->and($row->getAttribute('source_type'))->toBe($expectedSourceType)
        ->and($row->getAttribute('source_id'))->toBe($expectedSourceId);
})->with([
    // snapshot — only data, no source pointer
    'snapshot' => ['snapshot', ['label' => 'Poll', 'count' => 4], null, null],
    // reference — source pointer only, data empty
    'reference' => ['reference', [], 'App\\Models\\Poll', '99'],
    // both — snapshot data AND source pointer
    'both' => ['both', ['label' => 'Poll', 'count' => 4], 'App\\Models\\Poll', '99'],
]);

/**
 * Register a temporary stateful kind sharing test.counter's child model/table but
 * with the given reference policy, directly on the bound registry.
 */
function registerPolicyKind(string $slug, string $policy): void
{
    app(ExtensionRegistry::class)->register(new ExtensionTypeDefinition(
        slug: $slug,
        version: 1,
        payload: CounterData::class,
        interactive: false,
        storage: ExtensionTypeDefinition::STORAGE_CHILD_TABLE,
        referencePolicy: $policy,
        model: CounterExtension::class,
    ));
}

// ===========================================================================
// 6. panel-awareness — the child row lands in the panel's table, resolve scoped
// ===========================================================================

it('writes the child row to the prefixed panel table and resolves it panel-scoped', function (): void {
    $panel = (new Panel)
        ->id('crm')
        ->tablePrefix('crm_chat')
        ->channelType('messaging')
        ->models([
            'channel' => StatefulCrmChannel::class,
            'member' => StatefulCrmMember::class,
            'message' => StatefulCrmMessage::class,
        ]);

    $registry = new PanelRegistry;
    $registry->register((new Panel)->id('default')->channelType('messaging'));
    $registry->register($panel);
    app()->instance(PanelRegistry::class, $registry);

    (new PanelTablesBuilder)->createAll($panel);

    // The crm panel's stateful kind writes into its own prefixed child table.
    $crmTable = 'crm_chat_test_counter_extensions';
    (new PanelTablesBuilder)->createExtensionTable(panel: $panel, tableName: $crmTable);

    // A per-panel child model bound to the crm table, registered as a distinct
    // stateful kind so AttachExtensions routes its rows there.
    app(ExtensionRegistry::class)->register(new ExtensionTypeDefinition(
        slug: 'test.crm-counter',
        version: 1,
        payload: CounterData::class,
        interactive: false,
        storage: ExtensionTypeDefinition::STORAGE_CHILD_TABLE,
        referencePolicy: ExtensionTypeDefinition::POLICY_BOTH,
        model: StatefulCrmCounterExtension::class,
    ));

    $sender = statefulSender('eb7dd81b-c817-047f-0a97-6e6b3b1db5ff');

    $channel = StatefulCrmChannel::query()->create([
        'type' => 'messaging',
        'created_by' => (string) $sender->getChatomId(),
    ]);

    StatefulCrmMember::query()->create([
        'channel_id' => $channel->getKey(),
        'user_id' => $sender->getChatomId(),
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    $message = statefulService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: ChatomDocument::fromArray([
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
        panel: 'crm',
    ));

    try {
        // The row physically lives in the prefixed child table...
        expect(StatefulCrmCounterExtension::query()->count())->toBe(1)
            ->and(StatefulCrmCounterExtension::query()->firstOrFail()->getAttribute('panel'))->toBe('crm')
            // ...and NOT in the shared default-panel child table.
            ->and(CounterExtension::query()->count())->toBe(0);

        StatefulCrmCounterExtension::query()
            ->where('instance_id', 'crm-1')
            ->update(['data' => ['label' => 'CRM', 'count' => 11]]);

        // The panel-scoped batch resolve surfaces the prefixed table's live state.
        $resolved = app(MessageExtensionResolver::class)->resolveMany(
            messages: [$message->fresh()],
            panel: 'crm',
        );

        $entries = $resolved[(string) $message->getKey()] ?? [];

        expect($entries)->toHaveCount(1)
            ->and($entries[0]->instanceId)->toBe('crm-1')
            ->and($entries[0]->data)->toBe(['label' => 'CRM', 'count' => 11]);
    } finally {
        Schema::dropIfExists($crmTable);
        (new PanelTablesBuilder)->dropAll($panel);
    }
});

// ===========================================================================
// 6b. read-resolver fallback (FIX 3) — a standalone MessageResource resolves
//     extensions[] panel-scoped from the message's OWN panel, NOT message_id alone
// ===========================================================================

it('resolves extensions[] panel-scoped from the message when no batch is stashed (FIX 3)', function (): void {
    $sender = statefulSender();
    $channel = statefulChannel($sender);

    // A default-panel message carrying a stateful counter node — its child row is
    // written to the shared default table with panel = 'default'.
    $message = statefulService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: counterDocument(instanceId: 'cnt-1', data: ['label' => 'Votes', 'count' => 3], version: 1),
    ));

    // The message's own child row holds count = 3 under panel 'default'.
    CounterExtension::query()
        ->where('instance_id', 'cnt-1')
        ->update(['data' => ['label' => 'Votes', 'count' => 3]]);

    // A HOSTILE cross-panel row: SAME message_id and instance_id, but a DIFFERENT
    // panel and a different count. Under a null-panel resolve it would be matched
    // by message_id alone and clobber the read surface; FIX 3 scopes the fallback
    // to the message's own panel, so this row must NOT be merged.
    CounterExtension::query()->create([
        'panel' => 'other',
        'message_id' => (string) $message->getKey(),
        'instance_id' => 'cnt-1',
        'version' => 1,
        'data' => ['label' => 'Votes', 'count' => 999],
    ]);

    // Build the resource WITHOUT withResolvedExtensions() — the standalone/nested
    // path that falls back to a per-message resolve through the container resolver.
    // response()->getData(true) fully serializes the nested ExtensionResource
    // collection to arrays (under the default `data` wrapper), mirroring the API.
    $payload = MessageResource::make($message->fresh())
        ->response(Request::create('/'))
        ->getData(assoc: true)['data'];

    expect($payload['extensions'])->toHaveCount(1)
        ->and($payload['extensions'][0]['instanceId'])->toBe('cnt-1')
        // the message's OWN panel row (count 3) — NOT the cross-panel row (count 999)
        ->and($payload['extensions'][0]['data'])->toBe(['label' => 'Votes', 'count' => 3]);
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
        $messages[] = statefulService()->send(new SendMessageData(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: '',
            content: counterDocument(instanceId: "cnt-{$tag}", data: ['label' => $tag, 'count' => $i]),
        ));
    }

    expect(CounterExtension::query()->count())->toBe(3);

    $queries = [];

    DB::listen(function ($query) use (&$queries): void {
        if (str_contains($query->sql, CounterExtension::TABLE)) {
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
// per-panel fixtures (mirror PanelAwareSendTest)
// ===========================================================================

class StatefulCrmChannel extends Channel
{
    use HasChatomPanel;

    protected string $chatomPanel = 'crm';

    protected string $chatomEntity = 'channels';
}

class StatefulCrmMember extends ChannelMember
{
    use HasChatomPanel;

    protected string $chatomPanel = 'crm';

    protected string $chatomEntity = 'members';
}

class StatefulCrmMessage extends Message
{
    use HasChatomPanel;

    protected string $chatomPanel = 'crm';

    protected string $chatomEntity = 'messages';
}

/**
 * The crm panel's per-panel stateful-extension child model, bound to the prefixed
 * table — the per-panel sibling a real stateful kind ships per panel (mirrors the
 * CounterExtension fixture shape; the fixture model is final, so this is a parallel
 * thin model, not a subclass).
 */
class StatefulCrmCounterExtension extends Model
{
    use HasChatomKey;

    public const TABLE = 'crm_chat_test_counter_extensions';

    protected $guarded = [];

    public function getTable(): string
    {
        return self::TABLE;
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
