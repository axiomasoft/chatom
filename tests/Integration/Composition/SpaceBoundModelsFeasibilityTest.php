<?php

declare(strict_types=1);

use Chatom\Attachments\Internal\Plugin\AttachmentPurgeMember;
use Chatom\Attachments\Internal\Plugin\AttachmentsCapabilityEvaluator;
use Chatom\Capabilities\Contracts\Capabilities;
use Chatom\Capabilities\Enums\CapabilityState;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\CompiledSections;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Forum\ForumSpaceProvider;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Reads\SnapshotMapper;
use Chatom\Messages\Models\Message;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\SchemaFixtures;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaAttachment;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaChannel;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaMember;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaMessage;
use Chatom\Tests\Fixtures\Spaces\Bound\BetaAttachment;
use Chatom\Tests\Fixtures\Spaces\Bound\BetaChannel;
use Chatom\Tests\Fixtures\Spaces\Bound\BetaMember;
use Chatom\Tests\Fixtures\Spaces\Bound\BetaMessage;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * O2.1 part 1 (D10): the existing per-space subclass carries the space identity through the whole life of a model.
 * Two spaces share the same bigint ids, but differ in prefix, table map and connection; no model needs a runtime
 * setTable()/setConnection(). The forum declares no file model, and a host adds one through chatom-forum.models after
 * `chatom:make-space forum --entities-only`.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->bootedSpaces = app(SpaceRegistry::class);
    $this->bootedSchema = app(CompiledSchema::class);
});

afterEach(function (): void {
    app()->instance(SpaceRegistry::class, $this->bootedSpaces);
    app()->instance(CompiledSchema::class, $this->bootedSchema);
    app()->forgetInstance(SchemaStepRunner::class);
    IsolatedSpaceDatabase::tearDown();

    if (File::isDirectory(app_path('Chatom'))) {
        File::deleteDirectory(app_path('Chatom'));
    }
});

/** @return array{alpha: Space, beta: Space} */
function boundFixtureSpaces(string $alphaPrefix = 'alpha_chat', bool $register = true): array
{
    if ($register) {
        IsolatedSpaceDatabase::register('space_alpha');
        IsolatedSpaceDatabase::register('space_beta');
    }

    $alpha = (new Space)
        ->id('alpha')->idStrategy('bigint')
        ->tablePrefix($alphaPrefix)
        ->connection('space_alpha')
        ->channelType('messaging')
        ->features(['attachments' => true])
        ->models([
            'channel' => AlphaChannel::class,
            'member' => AlphaMember::class,
            'message' => AlphaMessage::class,
            'attachment' => AlphaAttachment::class,
        ]);
    $beta = (new Space)
        ->id('beta')->idStrategy('bigint')
        ->tablePrefix('beta_chat')
        ->tables(['messages' => 'beta_posts'])
        ->connection('space_beta')
        ->channelType('messaging')
        ->features(['attachments' => true])
        ->models([
            'channel' => BetaChannel::class,
            'member' => BetaMember::class,
            'message' => BetaMessage::class,
            'attachment' => BetaAttachment::class,
        ]);

    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, (new Space)->id('default')->channelType('messaging'));
    $registry = spaceRegistryFixture($registry, $alpha);
    $registry = spaceRegistryFixture($registry, $beta);

    return ['alpha' => $registry->get('alpha'), 'beta' => $registry->get('beta')];
}

/** Rows of one space with the SAME ids (1) in both spaces. */
function boundSeed(string $channel, string $message, string $attachment, string $label): void
{
    $channel::query()->create(['id' => 1, 'type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => 1]);
    $message::query()->create([
        'id' => 1, 'channel_id' => 1, 'sender_type' => 'user', 'sender_id' => 1,
        'type' => 'regular', 'status' => 'sent', 'body' => $label,
    ]);
    $attachment::query()->create([
        'id' => 1, 'message_id' => 1, 'channel_id' => 1, 'type' => 'document', 'size_bytes' => 10,
        'url' => "https://files.example/{$label}", 'name' => $label,
    ]);
}

/** A queued job that keeps a live model and, separately, the space id + row id. */
final class BoundSpaceJob
{
    use Dispatchable, SerializesModels;

    public function __construct(public Message $message, public string $space, public int $id) {}
}

dataset('bound spaces', [
    'alpha' => fn (): array => ['alpha', AlphaChannel::class, AlphaMessage::class, AlphaAttachment::class, 'alpha_chat_messages', 'alpha_chat_channels', 'alpha_chat_attachments', 'space_alpha'],
    'beta' => fn (): array => ['beta', BetaChannel::class, BetaMessage::class, BetaAttachment::class, 'beta_posts', 'beta_chat_channels', 'beta_chat_attachments', 'space_beta'],
]);

it('keeps the space through newQuery, hydration, newInstance, relations, refresh/save and queue restore', function (
    string $space, string $channel, string $message, string $attachment, string $messages, string $channels, string $attachments, string $connection,
): void {
    $spaces = boundFixtureSpaces();
    (new SchemaFixtures)->migrate($spaces['alpha']);
    (new SchemaFixtures)->migrate($spaces['beta']);
    boundSeed(AlphaChannel::class, AlphaMessage::class, AlphaAttachment::class, 'alpha');
    boundSeed(BetaChannel::class, BetaMessage::class, BetaAttachment::class, 'beta');

    // newQuery
    $model = $message::query()->getModel();
    expect($model->getTable())->toBe($messages)
        ->and($model->getConnectionName())->toBe($connection)
        ->and($model->getKeyType())->toBe('int')
        ->and($model->getIncrementing())->toBeTrue();

    // hydration
    $loaded = $message::query()->find(1);
    expect($loaded)->toBeInstanceOf($message)
        ->and($loaded->body)->toBe($space)
        ->and($loaded->getTable())->toBe($messages)
        ->and($loaded->getConnectionName())->toBe($connection);

    // newInstance / newFromBuilder / replicate / clone
    foreach ([$loaded->newInstance(), $loaded->newInstance([], true), $loaded->replicate(), clone $loaded] as $copy) {
        expect($copy)->toBeInstanceOf($message)
            ->and($copy->getTable())->toBe($messages)
            ->and($copy->getConnectionName())->toBe($connection);
    }

    // relations: newRelatedInstance
    $related = $loaded->channel;
    expect($related)->toBeInstanceOf($channel)
        ->and($related->getTable())->toBe($channels)
        ->and($related->getConnectionName())->toBe($connection);

    $files = $attachment::query()->where('message_id', $loaded->getKey())->get();
    expect($files)->toHaveCount(1)
        ->and($files->first())->toBeInstanceOf($attachment)
        ->and($files->first()->getTable())->toBe($attachments)
        ->and($files->first()->name)->toBe($space);

    // refresh / save
    $loaded->body = "{$space} edited";
    $loaded->save();
    $loaded->refresh();
    expect($loaded->body)->toBe("{$space} edited")
        ->and(DB::connection($connection)->table($messages)->where('id', 1)->value('body'))->toBe("{$space} edited");

    // queue serialize / restore: the live model, and the space id + row id
    $restored = unserialize(serialize(new BoundSpaceJob($loaded, $space, 1)));
    expect($restored->message)->toBeInstanceOf($message)
        ->and($restored->message->getTable())->toBe($messages)
        ->and($restored->message->getConnectionName())->toBe($connection)
        ->and($restored->message->body)->toBe("{$space} edited");

    $byId = app(SpaceRegistry::class)->get($restored->space)->model('message');
    expect($byId::query()->find($restored->id)?->body)->toBe("{$space} edited");
})->with('bound spaces');

it('does not let one space see or change the rows of the other with the same ids', function (): void {
    $spaces = boundFixtureSpaces();
    (new SchemaFixtures)->migrate($spaces['alpha']);
    (new SchemaFixtures)->migrate($spaces['beta']);
    boundSeed(AlphaChannel::class, AlphaMessage::class, AlphaAttachment::class, 'alpha');
    boundSeed(BetaChannel::class, BetaMessage::class, BetaAttachment::class, 'beta');

    AlphaMessage::query()->find(1)->update(['body' => 'alpha only']);

    expect(BetaMessage::query()->find(1)->body)->toBe('beta')
        ->and(AlphaAttachment::query()->where('message_id', 1)->first()->name)->toBe('alpha')
        ->and(BetaAttachment::query()->where('message_id', 1)->first()->name)->toBe('beta')
        ->and(Schema::connection('space_alpha')->hasTable('beta_posts'))->toBeFalse()
        ->and(Schema::connection('space_beta')->hasTable('alpha_chat_messages'))->toBeFalse();
});

it('writes a new row to the new tables after the space is relocated', function (): void {
    $spaces = boundFixtureSpaces();
    (new SchemaFixtures)->migrate($spaces['alpha']);
    boundSeed(AlphaChannel::class, AlphaMessage::class, AlphaAttachment::class, 'alpha');

    expect((new AlphaMessage)->getTable())->toBe('alpha_chat_messages');

    $moved = boundFixtureSpaces(alphaPrefix: 'alpha_moved', register: false)['alpha'];
    DB::connection('space_alpha')->table('migrations')->where('migration', 'like', '%_chatom_alpha_%')->delete();
    (new SchemaFixtures)->migrate($moved);

    // The same class now resolves the relocated table; the old rows stay where they were.
    expect((new AlphaMessage)->getTable())->toBe('alpha_moved_messages');

    AlphaChannel::query()->create(['id' => 1, 'type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => 1]);
    $fresh = AlphaMessage::query()->create([
        'channel_id' => 1, 'sender_type' => 'user', 'sender_id' => 1, 'type' => 'regular', 'status' => 'sent', 'body' => 'after relocation',
    ]);

    expect($fresh->getTable())->toBe('alpha_moved_messages')
        ->and(DB::connection('space_alpha')->table('alpha_moved_messages')->count())->toBe(1)
        ->and(DB::connection('space_alpha')->table('alpha_chat_messages')->count())->toBe(1);
});

/** The forum space exactly as ForumSpaceProvider builds it for the given settings; the provider is validated too. */
function forumSpaceFor(array $models = [], array $features = []): Space
{
    $settings = new ForumSettings('forum', null, 'forum_topic', 'member', ['flat'], 'flat', $models, $features);
    $sections = new CompiledSections([...app(RuntimeDefinitions::class)->settings, ForumSettings::class => $settings], [], []);
    $provider = new ForumSpaceProvider;
    $space = $provider->resolve($sections);
    $provider->validate(['forum' => materializeSpaceFixture($space)]);

    return $space;
}

it('runs the forum without a file model: no attachment entity, no attachments feature', function (): void {
    $space = app(SpaceRegistry::class)->get('forum');

    expect(class_exists('Chatom\\Forum\\Internal\\Models\\ForumAttachment'))->toBeFalse()
        ->and($space->featureEnabled('attachments'))->toBeFalse()
        ->and($space->featureEnabled('reactions'))->toBeTrue()
        ->and($space->featureEnabled('threads'))->toBeTrue()
        ->and($space->featureEnabled('pins'))->toBeFalse()
        ->and($space->model('attachment'))->toBe(app(StorageSettings::class)->model('attachment'))
        ->and(app(Capabilities::class)->enabled(SpaceId::from('forum'), 'attachments'))->toBeFalse();
});

it('scaffolds only the missing entity models of an existing space with --entities-only', function (): void {
    expect(Artisan::call('chatom:make-space', ['name' => 'forum', '--entities-only' => true]))->toBe(0)
        ->and(File::exists(app_path('Chatom/Models/ForumAttachment.php')))->toBeTrue()
        ->and(File::exists(app_path('Chatom/Spaces/ForumChatSpace.php')))->toBeFalse();

    // The entities the forum space already binds are not scaffolded again.
    foreach (['Channel', 'Member', 'Message', 'Reaction', 'Mention'] as $entity) {
        expect(File::exists(app_path("Chatom/Models/Forum{$entity}.php")))->toBeFalse();
    }

    $path = app_path('Chatom/Models/ForumAttachment.php');
    expect(File::get($path))->toContain("protected string \$chatomSpace = 'forum';")
        ->toContain("protected string \$chatomEntity = 'attachments';")
        ->toContain('extends Attachment');

    // A file the host already edited is kept; without the option the same call refuses.
    File::append($path, "\n// host edit\n");
    expect(Artisan::call('chatom:make-space', ['name' => 'forum', '--entities-only' => true]))->toBe(0)
        ->and(File::get($path))->toContain('// host edit')
        ->and(Artisan::call('chatom:make-space', ['name' => 'forum']))->toBe(1);
});

it('refuses --entities-only for a space that is not registered', function (): void {
    expect(Artisan::call('chatom:make-space', ['name' => 'nowhere', '--entities-only' => true]))->toBe(1)
        ->and(File::isDirectory(app_path('Chatom')))->toBeFalse();
});

it('keeps the legacy forum attachment rows until the host binds a model: purge refuses, sweep skips', function (): void {
    $channel = ForumChannel::query()->create([
        'id' => 'cccccccc-cccc-7ccc-cccc-cccccccccccc', 'type' => 'forum_topic',
        'created_by_type' => 'user', 'created_by_id' => 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa',
    ]);
    $message = ForumMessage::query()->create([
        'id' => 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb', 'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa',
        'type' => 'regular', 'status' => 'sent', 'body' => 'legacy',
    ]);
    DB::table('chatom_forum_attachments')->insert([
        'id' => 'dddddddd-dddd-7ddd-dddd-dddddddddddd', 'message_id' => $message->getKey(), 'channel_id' => $channel->getKey(),
        'type' => 'document', 'url' => 'https://files.example/legacy', 'size_bytes' => 10, 'name' => 'legacy', 'state' => 'staging',
        'storage_key' => 'forum/legacy', 'created_at' => now()->subHours(3), 'updated_at' => now()->subHours(3),
    ]);
    $space = app(SpaceRegistry::class)->get('forum');

    expect(fn () => (new AttachmentPurgeMember)->purge($space->spaceId(), SnapshotMapper::message($message->attributesToArray())))
        ->toThrow(MessageRejectedException::class)
        ->and(Artisan::call('chatom:attachments:sweep', ['--minutes' => 60]))->toBe(0)
        ->and(DB::table('chatom_forum_attachments')->where('state', 'staging')->count())->toBe(1)
        ->and(DB::table('chatom_attachments')->count())->toBe(0);
});

it('runs the forum with files through a host-scaffolded model and reports a missing one', function (): void {
    Artisan::call('chatom:make-space', ['name' => 'forum', '--entities-only' => true]);
    require_once app_path('Chatom/Models/ForumAttachment.php');
    $host = 'App\\Chatom\\Models\\ForumAttachment';

    $space = spaceRegistryFixture(app(SpaceRegistry::class), forumSpaceFor(['attachment' => $host], ['attachments' => true]))->get('forum');
    $globalModels = app(StorageSettings::class)->models;

    expect($space->model('attachment'))->toBe($host)
        ->and($space->featureEnabled('attachments'))->toBeTrue()
        ->and((new $host)->getTable())->toBe('chatom_forum_attachments')
        ->and((new AttachmentsCapabilityEvaluator)->state($space, ['models' => $globalModels]))->toBe(CapabilityState::Enabled);

    // Two forum rows with the same id as a default-space row: the host model writes to the forum table only.
    $message = ForumMessage::query()->create([
        'id' => 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb', 'channel_id' => ($channel = ForumChannel::query()->create([
            'id' => 'cccccccc-cccc-7ccc-cccc-cccccccccccc', 'type' => 'forum_topic',
            'created_by_type' => 'user', 'created_by_id' => 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa',
        ]))->getKey(),
        'sender_type' => 'user', 'sender_id' => 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa',
        'type' => 'regular', 'status' => 'sent', 'body' => 'with a file',
    ]);
    $host::query()->create(['message_id' => $message->getKey(), 'channel_id' => $channel->getKey(), 'type' => 'document', 'size_bytes' => 10, 'url' => 'https://files.example/a', 'name' => 'a']);

    $files = $host::query()->where('message_id', $message->getKey())->get();
    expect($files)->toHaveCount(1)
        ->and($files->first())->toBeInstanceOf($host)
        ->and(DB::table('chatom_forum_attachments')->count())->toBe(1)
        ->and(DB::table('chatom_attachments')->count())->toBe(0);

    // CAP-ATT-001: the feature is on, but the forum has no model of its own for the entity.
    expect(fn () => forumSpaceFor([], ['attachments' => true]))
        ->toThrow(InvalidConfigurationException::class, 'CAP-ATT-001');
});
