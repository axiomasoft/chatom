<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Attachments\Data\AttachmentData;
use Chatom\Attachments\Enums\MediaState;
use Chatom\Attachments\Internal\Persistence\EloquentAttachmentStoreRepository;
use Chatom\Attachments\Internal\Plugin\AttachmentFileSource;
use Chatom\Attachments\Internal\Services\AttachmentService;
use Chatom\Attachments\Models\Attachment;
use Chatom\Attachments\Testing\StagedAttachment;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Capabilities\Internal\CapabilityRegistry;
use Chatom\Capabilities\Internal\Services\CapabilityCompiler;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Exceptions\ChannelArchivedException;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Internal\DefaultSpaceProvider;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Storage\Contracts\AddressableStorageDriver;
use Chatom\Storage\Contracts\MediaProbe;
use Chatom\Storage\Contracts\StorageDriver;
use Chatom\Storage\Data\MediaProbeResult;
use Chatom\Storage\Enums\MediaKind;
use Chatom\Storage\Internal\MediaProbes;
use Chatom\Testkit\DriverTesting;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Drives the chatom Attachments upload slice end-to-end against the real
 * registered route on SQLite + a faked storage disk, mirroring HttpAccessLayerTest
 * / PinHttpTest: a header-driven ActorProvider bound via config reads the acting
 * actor identifier from X-Chatom-Actor, so each request acts as a distinct subject.
 *
 *   POST channels/{channel}/attachments   (chatom.channels.attachments -> 201 AttachmentResource)
 *
 * The pipeline under test: UploadAttachmentRequest (required|file|max) -> membership
 * (forChannel->view; not_a_member 403, channel_not_found 404) -> the space's
 * 'attachments' feature flag (attachments.disabled 422) -> AttachmentService::upload
 * (MIME->type, space-aware type/size validation, store via the StorageDriver) ->
 * 201 AttachmentResource (type/url/size_bytes/name/meta).
 *
 * The default storage driver is 'flysystem', so each test fakes the configured
 * attachments disk (chatom-attachments.disk) — no real bytes leave the test.
 */
uses(DatabaseMigrations::class);

// ---------------------------------------------------------------------------
// Test actor wiring — a header-driven ActorProvider bound via config
// ---------------------------------------------------------------------------

function attachmentActor(string|int $id): Actor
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
            return 'Actor '.$this->id;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

beforeEach(function (): void {
    $resolver = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : attachmentActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return attachmentActor($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);

    ChatomConfig::set('chatom.drivers.broadcast', 'null');

    // The default storage driver is 'flysystem'; fake the configured attachments
    // disk so the upload writes to an in-memory disk, never a real filesystem.
    ChatomConfig::set('chatom-attachments.disk', 'attachments-test');
    $this->disk = Storage::fake('attachments-test');
});

afterEach(function (): void {
    // DatabaseMigrations runs the package rollback after this hook. Restore the
    // configured forum space if a test narrowed the registry to default only.
    app()->forgetInstance(SpaceRegistry::class);
});

// ---------------------------------------------------------------------------
// Helpers — request headers, routes, channel/member fixtures, space registry
// ---------------------------------------------------------------------------

/**
 * @return array<string, string>
 */
function attachmentHeaders(string|int $actorId): array
{
    return ['X-Chatom-Actor' => (string) $actorId];
}

function attachmentUrl(string $name, array $parameters = []): string
{
    return route('chatom.'.$name, $parameters);
}

/**
 * A persisted channel on the default-space schema with the actor seated at the
 * given role.
 */
function attachmentChannelWithMember(
    string|int $actorId,
    string $type = 'messaging',
    MemberRole $role = MemberRole::Member,
): Channel {
    $channel = Channel::query()->create([
        'type' => $type,
        'name' => null,
        'created_by_type' => 'user', 'created_by_id' => 'c1acd519-2d4c-7b0f-b3fd-bf11e1a0542b',
    ]);

    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $actorId,
        'channel_role' => $role,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

/**
 * Swap in a fresh SpaceRegistry whose default space applies the given mutation
 * (e.g. turning the 'attachments' feature off), so the controller's space-aware
 * feature check reads it. The channel still lives on the default schema.
 *
 * @param  callable(Space):Space  $mutate
 */
function attachmentRegisterDefaultSpace(callable $mutate): void
{
    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, $mutate((new DefaultSpaceProvider)->space(new Space)));

    app()->instance(SpaceRegistry::class, $registry);
    app()->instance(
        CapabilityRegistry::class,
        CapabilityCompiler::compile(
            spaces: $registry,
            nodes: app(NodeRegistry::class),
            config: ['models' => app(StorageSettings::class)->models, 'table_names' => app(StorageSettings::class)->tables],
        ),
    );
}

// ===========================================================================
// 1. upload happy — a member uploads an image -> 201 AttachmentResource
// ===========================================================================

it('stages an attachment with immutable channel identity without storing binary bytes', function (): void {
    $actor = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = attachmentChannelWithMember($actor);
    $data = new AttachmentData(type: MediaKind::Image, url: 'fixture/image.png', sizeBytes: 12, name: 'image.png');
    $staged = StagedAttachment::forChannel($data, attachmentActor($actor), ChannelId::from((string) $channel->getKey()));
    $row = Attachment::query()->sole();
    expect($staged->url)->toBe((string) $row->getKey())
        ->and((string) $row->channel_id)->toBe((string) $channel->getKey())
        ->and($row->message_id)->toBeNull()->and($row->state)->toBe(MediaState::Validated)
        ->and($this->disk->allFiles())->toBe([]);
});

it('lets a member upload an image: 201 with the AttachmentResource shape', function (): void {
    $channel = attachmentChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $response = $this->postJson(
        attachmentUrl('channels.attachments', ['channel' => $channel->getKey()]),
        ['file' => UploadedFile::fake()->image('p.jpg')],
        attachmentHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    );

    $response->assertCreated()
        ->assertJsonStructure(['data' => ['type', 'url', 'size_bytes', 'name', 'meta']])
        ->assertJsonPath('data.type', MediaKind::Image->value)
        ->assertJsonPath('data.name', 'p.jpg')
        ->assertJsonPath('data.meta', []);

    $payload = $response->json('data');

    expect($payload['type'])->toBe('image')
        ->and($payload['state'])->toBe('validated')
        ->and($payload['url'])->toBe($payload['id'])
        ->and($payload['size_bytes'])->toBeInt()->toBeGreaterThan(0);

    $stored = Attachment::query()->findOrFail($payload['id']);
    $this->disk->assertExists($stored->storage_key);
    expect($stored->storage_key)->toStartWith("chatom/default/{$stored->channel_id}/")
        ->and(basename($stored->storage_key))->toMatch('/^[0-9a-f]{48}$/D')
        ->not->toBe((string) $stored->getKey())
        ->and(Message::query()->count())->toBe(0);
});

it('stores the binary under a space- and channel-namespaced prefix', function (): void {
    $channel = attachmentChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $id = $this->postJson(
        attachmentUrl('channels.attachments', ['channel' => $channel->getKey()]),
        ['file' => UploadedFile::fake()->image('p.jpg')],
        attachmentHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->json('data.id');

    $stored = Attachment::query()->findOrFail($id);
    $path = (string) $stored->storage_key;

    // pathFor(): chatom/{space}/{channel}/{uuid.ext} — default space, this channel.
    expect($path)->toStartWith("chatom/default/{$channel->getKey()}/");
});

it('lets the authoritative per-type limit exceed the default upload limit', function (): void {
    $actor = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = attachmentChannelWithMember($actor);
    ChatomConfig::set('chatom-attachments.max_size', ['default' => 1, 'image' => 1_000_000]);

    $this->postJson(attachmentUrl('channels.attachments', ['channel' => $channel->getKey()]),
        ['file' => UploadedFile::fake()->image('p.jpg')], attachmentHeaders($actor))->assertCreated();
});

it('bounds display names and keeps uploaded object keys opaque', function (): void {
    $actor = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = attachmentChannelWithMember($actor);
    $this->postJson(attachmentUrl('channels.attachments', ['channel' => $channel->getKey()]),
        ['file' => UploadedFile::fake()->create(str_repeat('x', 300).'.txt', 1)], attachmentHeaders($actor))->assertCreated();
    $row = Attachment::query()->sole();
    expect(mb_strlen($row->name))->toBe(255)
        ->and(basename($row->storage_key))->toMatch('/^[0-9a-f]{48}$/D');
});

it('rejects an archived channel on the attachment service path', function (): void {
    $actor = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = attachmentChannelWithMember($actor);
    $channel->update(['archived_at' => now()]);

    expect(fn () => app(AttachmentService::class)->uploadToChannel(ChannelId::from((string) $channel->getKey()),
        UploadedFile::fake()->image('p.jpg'), actor: attachmentActor($actor)))
        ->toThrow(ChannelArchivedException::class);
    expect(Attachment::query()->count())->toBe(0);
});

it('keeps attachment indices in finalize order and rejects alternate token spellings', function (): void {
    $actor = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = attachmentChannelWithMember($actor);
    $channelId = ChannelId::from((string) $channel->getKey());
    $first = StagedAttachment::forChannel(new AttachmentData(MediaKind::Image, 'fixture/first.png', 12, 'first.png'), attachmentActor($actor), $channelId);
    $second = StagedAttachment::forChannel(new AttachmentData(MediaKind::Image, 'fixture/second.png', 13, 'second.png'), attachmentActor($actor), $channelId);
    $message = Message::query()->create([
        'channel_id' => $channel->getKey(), 'position' => 1, 'position_source' => 'backfill',
        'sender_type' => 'user', 'sender_id' => $actor, 'type' => MessageType::Regular, 'status' => MessageStatus::Sent, 'body' => 'files',
    ]);
    $store = app(EloquentAttachmentStoreRepository::class);
    expect(fn () => $store->finalizeForMessage((string) $message->getKey(),
        [new AttachmentData(MediaKind::Image, strtoupper($first->url), 12, 'first.png')], attachmentActor($actor), $channelId->value))
        ->toThrow(MessageRejectedException::class);
    $store->finalizeForMessage((string) $message->getKey(), [$second, $first], attachmentActor($actor), $channelId->value);
    $files = app(AttachmentFileSource::class)->files(app(SpaceDefinitions::class)->default(), [(string) $message->getKey()]);
    expect(array_map(static fn ($file): ?string => $file->name, $files[(string) $message->getKey()]))->toBe(['second.png', 'first.png']);
});

it('rejects malformed attachment metadata as validation failures', function (array $overrides): void {
    $actor = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = attachmentChannelWithMember($actor);
    $this->postJson(route('chatom.messages.store', ['channel' => $channel->getKey()]), [
        'body' => 'files', 'attachments' => [[...['type' => 'image', 'url' => 'token', 'size_bytes' => 12], ...$overrides]],
    ], attachmentHeaders($actor))->assertUnprocessable();
})->with([[['type' => 'unknown']], [['size_bytes' => '12']]]);

it('keeps hostile filenames out of storage paths and never overwrites another upload', function (): void {
    $actorId = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = attachmentChannelWithMember($actorId);
    $service = app(AttachmentService::class);
    $files = [];

    try {
        foreach (['first', 'second'] as $bytes) {
            $path = tempnam(sys_get_temp_dir(), 'chatom-upload-');
            file_put_contents($path, $bytes);
            $files[] = $path;
        }

        $first = $service->uploadToChannel(
            ChannelId::from((string) $channel->getKey()),
            new UploadedFile($files[0], '../../same.txt', 'text/plain', null, true),
            actor: attachmentActor($actorId),
        );
        $second = $service->uploadToChannel(
            ChannelId::from((string) $channel->getKey()),
            new UploadedFile($files[1], '../../same.txt', 'text/plain', null, true),
            actor: attachmentActor($actorId),
        );

        $firstPath = (string) $first->storage_key;
        $secondPath = (string) $second->storage_key;

        expect($first->name)->toBe('same.txt')
            ->and($second->name)->toBe('same.txt')
            ->and($firstPath)->toStartWith("chatom/default/{$channel->getKey()}/")
            ->and($secondPath)->toStartWith("chatom/default/{$channel->getKey()}/")
            ->and($firstPath)->not->toBe($secondPath)
            ->and($firstPath)->not->toContain('..')
            ->and($this->disk->get($firstPath))->toBe('first')
            ->and($this->disk->get($secondPath))->toBe('second');
    } finally {
        foreach ($files as $path) {
            @unlink($path);
        }
    }
});

// ===========================================================================
// 2. MIME -> type — the inferred MediaKind follows the file's MIME
// ===========================================================================

dataset('attachment_mime_to_type', [
    'image bytes -> image' => [fn () => UploadedFile::fake()->image('p.jpg'), 'image'],
    'plain text -> document' => [fn () => UploadedFile::fake()->createWithContent('notes.txt', 'plain text'), 'document'],
    'pdf-labeled bytes -> document' => [fn () => UploadedFile::fake()->create('d.pdf', 8, 'application/pdf'), 'document'],
]);

it('infers the MediaKind from server-identified bytes', function (callable $file, string $expectedType): void {
    $channel = attachmentChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $this->postJson(
        attachmentUrl('channels.attachments', ['channel' => $channel->getKey()]),
        ['file' => $file()],
        attachmentHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertCreated()
        ->assertJsonPath('data.type', $expectedType);
})->with('attachment_mime_to_type');

// ===========================================================================
// 3. type-not-allowed — a type outside the space allow-list is rejected (422)
// ===========================================================================

it('422s a type outside the configured allow-list and stores nothing', function (): void {
    // Only images are allowed; a pdf is a document -> rejected by AttachmentService.
    ChatomConfig::set('chatom-attachments.allowed_types', ['image']);

    $channel = attachmentChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $response = $this->postJson(
        attachmentUrl('channels.attachments', ['channel' => $channel->getKey()]),
        ['file' => UploadedFile::fake()->create('d.pdf', 4, 'application/pdf')],
        attachmentHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    );

    $response->assertStatus(422);

    // AttachmentService raises MessageRejectedException(reason: attachment_type_not_allowed);
    // the renderer maps the class basename to the error code and carries the reason
    // as the message. The type-not-allowed cause therefore surfaces in `message`.
    expect($response->json('detail'))->toBe('attachment_type_not_allowed');

    // Nothing was stored — the rejection happens before the driver is touched.
    expect($this->disk->allFiles())->toBe([]);
});

it('accepts an allowed type under the same allow-list (control)', function (): void {
    ChatomConfig::set('chatom-attachments.allowed_types', ['image']);

    $channel = attachmentChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $this->postJson(
        attachmentUrl('channels.attachments', ['channel' => $channel->getKey()]),
        ['file' => UploadedFile::fake()->image('ok.jpg')],
        attachmentHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertCreated()
        ->assertJsonPath('data.type', 'image');
});

// ===========================================================================
// 4. size too large — over the per-type ceiling -> 413
// ===========================================================================

it('413s a file over the per-type size ceiling', function (): void {
    // A per-type ceiling (no 'default' key) keeps the FormRequest max: rule off
    // (it reads only max_size.default), so the over-limit file reaches the service
    // and is rejected there with AttachmentTooLargeException -> 413.
    ChatomConfig::set('chatom-attachments.max_size', ['default' => 26_214_400, 'image' => 1]);

    $channel = attachmentChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $response = $this->postJson(
        attachmentUrl('channels.attachments', ['channel' => $channel->getKey()]),
        // 2 KiB image: well over the 1024-byte image ceiling.
        ['file' => UploadedFile::fake()->image('big.jpg')],
        attachmentHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    );

    $response->assertStatus(413)
        ->assertJson(['code' => 'attachments.too_large']);

    expect($this->disk->allFiles())->toBe([]);
});

it('accepts a file under the per-type ceiling (boundary control)', function (): void {
    ChatomConfig::set('chatom-attachments.max_size', ['default' => 26_214_400, 'image' => 5 * 1024]);

    $channel = attachmentChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $this->postJson(
        attachmentUrl('channels.attachments', ['channel' => $channel->getKey()]),
        ['file' => UploadedFile::fake()->image('small.jpg')],
        attachmentHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertCreated()
        ->assertJsonPath('data.type', 'image');
});

// ===========================================================================
// 5. membership — outsider of a private channel 404 channel_not_found (visibility before ability), unknown channel 404
// ===========================================================================

it('404s channel_not_found when an outsider uploads to a private channel, as for a missing one', function (): void {
    $channel = attachmentChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $this->postJson(
        attachmentUrl('channels.attachments', ['channel' => $channel->getKey()]),
        ['file' => UploadedFile::fake()->image('p.jpg')],
        attachmentHeaders('bed945e0-718a-8762-91b2-2dd13f70586a'),
    )->assertStatus(404)
        ->assertJson(['code' => 'channel_not_found']);

    expect($this->disk->allFiles())->toBe([]);
});

it('404s channel_not_found when uploading to an unknown channel', function (): void {
    $this->postJson(
        attachmentUrl('channels.attachments', ['channel' => 'b6957d04-6266-83da-3854-974e02e35fdd']),
        ['file' => UploadedFile::fake()->image('p.jpg')],
        attachmentHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertStatus(404)
        ->assertJson(['code' => 'channel_not_found']);

    expect($this->disk->allFiles())->toBe([]);
});

// ===========================================================================
// 6. space feature flag — attachments off -> 422 attachments.disabled
// ===========================================================================

it('422s attachments.disabled when the space has attachments turned off', function (): void {
    // Default space with the 'attachments' feature explicitly disabled.
    attachmentRegisterDefaultSpace(fn (Space $space): Space => $space->feature('attachments', false));

    $channel = attachmentChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $this->postJson(
        attachmentUrl('channels.attachments', ['channel' => $channel->getKey()]),
        ['file' => UploadedFile::fake()->image('p.jpg')],
        attachmentHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertStatus(422)
        ->assertJson(['code' => 'attachments.disabled']);

    expect($this->disk->allFiles())->toBe([]);
});

it('uploads on the default space where attachments are enabled (control)', function (): void {
    // No space override: the built-in default space enables attachments out of the box.
    $channel = attachmentChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $this->postJson(
        attachmentUrl('channels.attachments', ['channel' => $channel->getKey()]),
        ['file' => UploadedFile::fake()->image('p.jpg')],
        attachmentHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertCreated();
});

// ===========================================================================
// 7. validation / auth — missing file 422, no actor 401
// ===========================================================================

it('422s an upload with no file (FormRequest validation)', function (): void {
    $channel = attachmentChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $this->postJson(
        attachmentUrl('channels.attachments', ['channel' => $channel->getKey()]),
        [],
        attachmentHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertStatus(422)
        ->assertJsonFragment(['pointer' => '#/file']);
});

it('401s the upload route when no actor can be resolved', function (): void {
    $channel = attachmentChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $this->postJson(
        attachmentUrl('channels.attachments', ['channel' => $channel->getKey()]),
        ['file' => UploadedFile::fake()->image('p.jpg')],
    )->assertStatus(401)
        ->assertJson(['code' => 'unauthenticated']);

    expect($this->disk->allFiles())->toBe([]);
});

it('rejects a client image MIME when the bytes are not an image', function (): void {
    $channel = attachmentChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $this->postJson(
        attachmentUrl('channels.attachments', ['channel' => $channel->getKey()]),
        ['file' => UploadedFile::fake()->create('p.jpg', 4, 'image/jpeg')],
        attachmentHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertStatus(422);

    expect($this->disk->allFiles())->toBe([])
        ->and(Attachment::query()->count())->toBe(0);
});

it('keeps a failed voice probe off the public response', function (): void {
    app()->forgetInstance(AttachmentService::class);
    $probe = new class implements MediaProbe
    {
        public function probe(UploadedFile $file, MediaKind $kind, MediaProbeResult $current): MediaProbeResult
        {
            throw new RuntimeException('probe failed');
        }
    };
    app()->instance($probe::class, $probe);
    app()->instance(MediaProbes::class, new MediaProbes(app(), [MediaKind::Image->value => $probe::class]));

    $channel = attachmentChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $this->postJson(
        attachmentUrl('channels.attachments', ['channel' => $channel->getKey()]),
        ['file' => UploadedFile::fake()->image('p.jpg')],
        attachmentHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertStatus(422);

    $row = Attachment::query()->first();

    expect($row)->not->toBeNull()
        ->and($row->state->value)->toBe('deleted')
        ->and($row->message_id)->toBeNull()
        ->and($this->disk->allFiles())->toBe([]);
});

it('replays a hidden message without its attachments, as a read of it would show none', function (): void {
    $actorId = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = attachmentChannelWithMember($actorId);
    $upload = $this->postJson(
        attachmentUrl('channels.attachments', ['channel' => $channel->getKey()]),
        ['file' => UploadedFile::fake()->image('secret-plan.jpg')],
        attachmentHeaders($actorId),
    )->assertCreated()->json('data');
    $send = fn () => $this->postJson(
        route('chatom.messages.store', ['channel' => $channel->getKey()]),
        [
            'body' => 'see attached',
            'client_message_id' => 'replay-attachment',
            'attachments' => [['type' => 'image', 'url' => $upload['url'], 'size_bytes' => $upload['size_bytes'], 'name' => 'secret-plan.jpg']],
        ],
        attachmentHeaders($actorId),
    );

    $first = $send()->assertCreated();
    expect($first->json('data.attachments'))->toHaveCount(1);

    Message::query()->whereKey($first->json('data.id'))->update(['status' => MessageStatus::Hidden]);

    $replay = $send()->assertCreated();

    expect($replay->json('data.body'))->toBeEmpty()
        ->and($replay->json('data.attachments') ?? [])->toBe([])
        ->and((string) $replay->getContent())->not->toContain('secret-plan');
});

it('rejects an unstaged attachment URL on the HTTP send path', function (): void {
    $actorId = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = attachmentChannelWithMember($actorId);

    $this->postJson(
        route('chatom.messages.store', ['channel' => $channel->getKey()]),
        [
            'body' => 'untrusted URL',
            'attachments' => [[
                'type' => 'image',
                'url' => 'https://untrusted.test/p.png',
                'size_bytes' => 1,
            ]],
        ],
        attachmentHeaders($actorId),
    )->assertStatus(422)
        ->assertJson(['reason' => 'attachment_not_validated']);

    expect(Message::query()->count())->toBe(0);
});

it('sweeps a blob left after a process stops between storage and validation', function (): void {
    $channel = attachmentChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $row = Attachment::query()->create([
        'message_id' => null,
        'channel_id' => (string) $channel->getKey(),
        'type' => MediaKind::Image,
        'url' => 'staging',
        'size_bytes' => 4,
        'state' => MediaState::Staging,
        'storage_driver' => 'flysystem',
    ]);
    $key = "chatom/default/{$channel->getKey()}/{$row->getKey()}";
    $row->fill(['url' => (string) $row->getKey(), 'storage_key' => $key]);
    $row->save();
    $this->disk->put($key, 'blob');
    $this->disk->assertExists($key);

    expect(Artisan::call('chatom:attachments:sweep', ['--minutes' => 0]))->toBe(0);

    $this->disk->assertMissing($key);
    expect($row->fresh()->state)->toBe(MediaState::Deleted);
});

it('reclaims unused validated uploads only when an expiry policy is supplied', function (): void {
    $channel = attachmentChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $key = "chatom/default/{$channel->getKey()}/unused";
    $this->disk->put($key, 'blob');
    $row = Attachment::query()->create([
        'channel_id' => (string) $channel->getKey(),
        'type' => MediaKind::Image,
        'url' => 'unused-token',
        'size_bytes' => 4,
        'state' => MediaState::Validated,
        'storage_key' => $key,
        'storage_driver' => 'flysystem',
    ]);

    expect(Artisan::call('chatom:attachments:sweep', ['--minutes' => 0]))->toBe(0)
        ->and($row->fresh()->state)->toBe(MediaState::Validated);
    $this->disk->assertExists($key);

    expect(Artisan::call('chatom:attachments:sweep', ['--minutes' => 0, '--validated-minutes' => 0]))->toBe(0)
        ->and($row->fresh()->state)->toBe(MediaState::Deleted);
    $this->disk->assertMissing($key);
});

it('retains an unfinished row when blob deletion fails and retries it later', function (): void {
    $driver = new class implements StorageDriver
    {
        public int $deletes = 0;

        public function store(UploadedFile $file, string $path): string
        {
            return 'memory://unused';
        }

        public function delete(string $url): bool
        {
            return ++$this->deletes > 1;
        }

        public function temporaryUrl(string $url, int $ttlSeconds = 3600): string
        {
            return $url;
        }
    };
    DriverTesting::register(app(), 'storage', 'retry-cleanup', fn () => $driver);

    $channel = attachmentChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $row = Attachment::query()->create([
        'message_id' => null,
        'channel_id' => (string) $channel->getKey(),
        'type' => MediaKind::Image,
        'url' => 'staging',
        'size_bytes' => 4,
        'state' => MediaState::Failed,
        'storage_key' => 'memory://orphan',
        'storage_driver' => 'retry-cleanup',
    ]);

    expect(Artisan::call('chatom:attachments:sweep', ['--minutes' => 0]))->toBe(1)
        ->and($row->fresh()->state)->toBe(MediaState::Failed);
    expect(Artisan::call('chatom:attachments:sweep', ['--minutes' => 0]))->toBe(0)
        ->and($row->fresh()->state)->toBe(MediaState::Deleted)
        ->and($driver->deletes)->toBe(2);
});

it('refuses an upload inside a database transaction before any bytes are written', function (): void {
    $actorId = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = attachmentChannelWithMember($actorId);
    $connection = DB::connection('testing');
    $connection->beginTransaction();

    try {
        $this->postJson(
            attachmentUrl('channels.attachments', ['channel' => $channel->getKey()]),
            ['file' => UploadedFile::fake()->image('inside.png')],
            attachmentHeaders($actorId),
        )->assertStatus(422)
            ->assertJson(['reason' => 'attachment_upload_in_transaction']);
    } finally {
        $connection->rollBack();
    }

    expect($this->disk->allFiles())->toBe([])
        ->and(Attachment::query()->count())->toBe(0);
});

it('applies channel membership to direct PHP uploads as well as HTTP uploads', function (): void {
    $channel = attachmentChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    expect(fn () => app(AttachmentService::class)->uploadToChannel(
        ChannelId::from((string) $channel->getKey()),
        UploadedFile::fake()->image('outsider.png'),
        actor: attachmentActor('819d33f2-58ad-419c-b05e-dd0c2f6ecc75'),
    ))->toThrow(ActionNotAllowedException::class);

    expect($this->disk->allFiles())->toBe([])
        ->and(Attachment::query()->count())->toBe(0);
});

it('refuses upload for muted members and guests lacking SendMessage before staging or bytes', function (string $role, string $entry): void {
    $actorId = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = attachmentChannelWithMember($actorId, role: $role === 'guest' ? MemberRole::Guest : MemberRole::Member);

    if ($role === 'muted') {
        ChannelMember::query()->where('channel_id', $channel->getKey())->update(['muted_until' => now()->addHour()]);
    } else {
        ChatomConfig::set('chatom.channel_types.messaging.grants.guest', []);
    }
    $file = UploadedFile::fake()->image('rejected.png');

    if ($entry === 'http') {
        $this->postJson(attachmentUrl('channels.attachments', ['channel' => $channel->getKey()]), ['file' => $file], attachmentHeaders($actorId))
            ->assertForbidden()->assertJsonPath('code', 'action_not_allowed');
    } else {
        expect(fn () => app(AttachmentService::class)->uploadToChannel(ChannelId::from((string) $channel->getKey()), $file, actor: attachmentActor($actorId)))
            ->toThrow(ActionNotAllowedException::class);
    }
    expect(Attachment::query()->count())->toBe(0)->and($this->disk->allFiles())->toBe([]);
})->with(['muted', 'guest'])->with(['http', 'php']);

it('refuses a channel id containing traversal before staging', function (): void {
    // The canonical key lookup refuses the id before the storage-path guard of AttachmentService::pathFor() runs.
    $actorId = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = attachmentChannelWithMember($actorId);
    $bad = 'channel/../outside';
    $channel->setAttribute('id', $bad);

    expect(fn () => app(AttachmentService::class)->uploadToChannel(ChannelId::from((string) $channel->getKey()), UploadedFile::fake()->image('bad.png'), actor: attachmentActor($actorId)))
        ->toThrow(ActionNotAllowedException::class);
    expect(Attachment::query()->count())->toBe(0)->and($this->disk->allFiles())->toBe([]);
});

it('never sweeps finalized rows and retains locators outside the attachment namespace', function (): void {
    $channel = attachmentChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $finalKey = 'chatom/default/'.$channel->getKey().'/final';
    $this->disk->put($finalKey, 'final');
    $this->disk->put('system/keep', 'private');
    $base = ['channel_id' => $channel->getKey(), 'type' => MediaKind::Image, 'url' => 'token', 'size_bytes' => 5, 'storage_driver' => 'flysystem', 'created_at' => now()->subHours(2)];
    $final = Attachment::query()->create([...$base, 'state' => MediaState::Finalized, 'storage_key' => $finalKey]);
    $invalid = Attachment::query()->create([...$base, 'state' => MediaState::Staging, 'storage_key' => 'system/keep']);
    $final->forceFill(['created_at' => now()->subHours(2)])->save();
    $invalid->forceFill(['created_at' => now()->subHours(2)])->save();
    expect(Artisan::call('chatom:attachments:sweep', ['--minutes' => 1, '--validated-minutes' => 1]))->toBe(1)
        ->and($final->fresh()->state)->toBe(MediaState::Finalized)
        ->and($invalid->fresh()->state)->toBe(MediaState::Staging);
    $this->disk->assertExists($finalKey);
    $this->disk->assertExists('system/keep');
});

it('stores the disk-relative key and finalizes to the public url on an S3-like disk', function (): void {
    $actorId = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = attachmentChannelWithMember($actorId);
    ChatomConfig::set('chatom-attachments.disk', 's3-like-test');
    $disk = S3LikeDisk::fake('s3-like-test');

    $id = $this->postJson(
        attachmentUrl('channels.attachments', ['channel' => $channel->getKey()]),
        ['file' => UploadedFile::fake()->image('p.jpg')],
        attachmentHeaders($actorId),
    )->assertCreated()->json('data.id');

    $stored = Attachment::query()->findOrFail($id);
    $key = $stored->storage_key;
    $disk->assertExists($key);
    expect($stored->storage_key)->toBe($key);

    $message = Message::query()->create([
        'channel_id' => $channel->getKey(),
        'position' => 1,
        'position_source' => 'backfill',
        'revision' => 1,
        'sender_type' => 'user', 'sender_id' => $actorId,
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => 'with attachment',
    ]);
    app(EloquentAttachmentStoreRepository::class)->finalizeForMessage(
        (string) $message->getKey(),
        [new AttachmentData(type: MediaKind::Image, url: $id, sizeBytes: (int) $stored->size_bytes, name: 'p.jpg')],
        attachmentActor($actorId),
        (string) $channel->getKey(),
    );

    $final = $stored->fresh();
    expect($final->state)->toBe(MediaState::Finalized)
        ->and($final->url)->toBe($disk->url($key))
        ->and($final->storage_key)->toBe($key);
});

it('sweeps abandoned staging blobs on an S3-like disk', function (): void {
    $channel = attachmentChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    ChatomConfig::set('chatom-attachments.disk', 's3-like-test');
    $disk = S3LikeDisk::fake('s3-like-test');
    $keys = [];

    foreach (range(1, 3) as $n) {
        $row = Attachment::query()->create([
            'message_id' => null,
            'channel_id' => (string) $channel->getKey(),
            'type' => MediaKind::Image,
            'url' => 'staging',
            'size_bytes' => 4,
            'state' => MediaState::Staging,
            'storage_driver' => 'flysystem',
        ]);
        $keys[] = $key = "chatom/default/{$channel->getKey()}/{$row->getKey()}";
        $row->fill(['url' => (string) $row->getKey(), 'storage_key' => $key]);
        $row->save();
        $disk->put($key, 'blob');
    }

    expect(Artisan::call('chatom:attachments:sweep', ['--minutes' => 0]))->toBe(0)
        ->and(Attachment::query()->where('state', MediaState::Staging)->count())->toBe(0)
        ->and(Attachment::query()->where('state', MediaState::Deleted)->count())->toBe(3);

    foreach ($keys as $key) {
        $disk->assertMissing($key);
    }
    expect($disk->allFiles())->toBe([]);
});

it('sweeps only uploads with a known timestamp at or before the cutoff', function (?int $age, bool $deleted): void {
    $this->freezeTime();
    $channel = attachmentChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $key = 'chatom/default/timestamp/blob';
    $this->disk->put($key, 'blob');
    $row = Attachment::query()->create([
        'channel_id' => (string) $channel->getKey(),
        'type' => MediaKind::Image,
        'url' => 'staging',
        'size_bytes' => 4,
        'state' => MediaState::Staging,
        'storage_key' => $key,
        'storage_driver' => 'flysystem',
    ]);
    $row->getConnection()->table($row->getTable())->where('id', $row->getKey())->update([
        'created_at' => $age === null ? null : now()->subMinutes($age),
    ]);

    expect(Artisan::call('chatom:attachments:sweep', ['--minutes' => 60]))->toBe(0)
        ->and($row->refresh()->state)->toBe($deleted ? MediaState::Deleted : MediaState::Staging)
        ->and($this->disk->exists($key))->toBe(! $deleted);
})->with([
    'old' => [61, true],
    'cutoff' => [60, true],
    'fresh' => [59, false],
    'missing timestamp' => [null, false],
]);

it('does not classify M3U8 playlist uploads (audio/x-mpegurl) as MediaKind::Voice', function (): void {
    $actorId = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = attachmentChannelWithMember($actorId);

    $probedKinds = [];
    app()->instance(MediaProbe::class, new class($probedKinds) implements MediaProbe
    {
        /** @param array<int, MediaKind> $kinds */
        public function __construct(private array &$kinds) {}

        public function probe(UploadedFile $file, MediaKind $kind, MediaProbeResult $current): MediaProbeResult
        {
            $this->kinds[] = $kind;

            return $current;
        }
    });

    $file = UploadedFile::fake()->createWithContent(
        'playlist.m3u8',
        "#EXTM3U\n#EXT-X-MEDIA-SEQUENCE:0\n#EXTINF:10.0,\nfile:///etc/passwd\n#EXT-X-ENDLIST\n",
    );

    $response = $this->post(
        route('chatom.channels.attachments', ['channel' => $channel->getKey()]),
        ['file' => $file],
        ['X-Chatom-Actor' => $actorId, 'Accept' => 'application/json'],
    )->assertCreated();

    expect($response->json('data.type'))->toBe(MediaKind::Document->value)
        ->and($probedKinds)->not->toContain(MediaKind::Voice);
});

it('rejects raw SVG, HTML, and XHTML uploads and SVG disguised as image/png', function (): void {
    $actorId = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = attachmentChannelWithMember($actorId);
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
    $html = '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>';

    // Raw SVG (both image/svg+xml and octet-stream client label) -> rejected as attachment_type_not_allowed.
    $rawSvgPath = tempnam(sys_get_temp_dir(), 'chatom-svg-');
    file_put_contents($rawSvgPath, $svg);
    $rawHtmlPath = tempnam(sys_get_temp_dir(), 'chatom-html-');
    file_put_contents($rawHtmlPath, $html);

    try {
        $this->post(
            route('chatom.channels.attachments', ['channel' => $channel->getKey()]),
            ['file' => new UploadedFile($rawSvgPath, 'vector.svg', 'image/svg+xml', null, true)],
            ['X-Chatom-Actor' => $actorId, 'Accept' => 'application/json'],
        )->assertStatus(422)->assertJsonPath('reason', 'attachment_type_not_allowed');

        $this->post(
            route('chatom.channels.attachments', ['channel' => $channel->getKey()]),
            ['file' => new UploadedFile($rawSvgPath, 'vector.bin', 'application/octet-stream', null, true)],
            ['X-Chatom-Actor' => $actorId, 'Accept' => 'application/json'],
        )->assertStatus(422)->assertJsonPath('reason', 'attachment_type_not_allowed');

        // SVG disguised as image/png -> rejected as attachment_mime_spoofed.
        $this->post(
            route('chatom.channels.attachments', ['channel' => $channel->getKey()]),
            ['file' => new UploadedFile($rawSvgPath, 'fake.png', 'image/png', null, true)],
            ['X-Chatom-Actor' => $actorId, 'Accept' => 'application/json'],
        )->assertStatus(422)->assertJsonPath('reason', 'attachment_mime_spoofed');

        // Raw HTML and XHTML -> rejected as attachment_type_not_allowed.
        $this->post(
            route('chatom.channels.attachments', ['channel' => $channel->getKey()]),
            ['file' => new UploadedFile($rawHtmlPath, 'page.html', 'text/html', null, true)],
            ['X-Chatom-Actor' => $actorId, 'Accept' => 'application/json'],
        )->assertStatus(422)->assertJsonPath('reason', 'attachment_type_not_allowed');

        $this->post(
            route('chatom.channels.attachments', ['channel' => $channel->getKey()]),
            ['file' => new UploadedFile($rawHtmlPath, 'page.xhtml', 'application/xhtml+xml', null, true)],
            ['X-Chatom-Actor' => $actorId, 'Accept' => 'application/json'],
        )->assertStatus(422)->assertJsonPath('reason', 'attachment_type_not_allowed');

        // Valid raster PNG still classifies as MediaKind::Image.
        $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
        $this->post(
            route('chatom.channels.attachments', ['channel' => $channel->getKey()]),
            ['file' => UploadedFile::fake()->createWithContent('pixel.png', (string) $pngBytes)],
            ['X-Chatom-Actor' => $actorId, 'Accept' => 'application/json'],
        )->assertCreated()->assertJsonPath('data.type', MediaKind::Image->value);
    } finally {
        @unlink($rawSvgPath);
        @unlink($rawHtmlPath);
    }
});

it('rejects spoofed audio/* and video/* client MIME types when bytes do not match', function (string $name, string $clientMime): void {
    $actorId = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = attachmentChannelWithMember($actorId);

    $path = tempnam(sys_get_temp_dir(), 'chatom-spoof-');
    file_put_contents($path, 'definitely plain text not media');

    try {
        $this->post(
            route('chatom.channels.attachments', ['channel' => $channel->getKey()]),
            ['file' => new UploadedFile($path, $name, $clientMime, null, true)],
            ['X-Chatom-Actor' => $actorId, 'Accept' => 'application/json'],
        )->assertStatus(422)->assertJsonPath('reason', 'attachment_mime_spoofed');
    } finally {
        @unlink($path);
    }
})->with([
    'spoofed audio/mpeg' => ['track.mp3', 'audio/mpeg'],
    'spoofed audio/ogg' => ['audio-clip.ogg', 'audio/ogg'],
    'spoofed video/mp4' => ['clip.mp4', 'video/mp4'],
]);

it('strips ASCII control characters and Unicode bidi/format characters from attachment display names', function (): void {
    $actorId = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = attachmentChannelWithMember($actorId);

    $path = tempnam(sys_get_temp_dir(), 'chatom-name-');
    file_put_contents($path, 'safe plain text payload');

    try {
        $rloName = "invoice\u{202E}fdp.exe\r\n\x07\x7f";
        $uploaded = app(AttachmentService::class)->uploadToChannel(
            ChannelId::from((string) $channel->getKey()),
            new UploadedFile($path, $rloName, 'text/plain', null, true),
            actor: attachmentActor($actorId),
        );

        expect($uploaded->name)->toBe('invoicefdp.exe')
            ->and($uploaded->name)->not->toContain("\u{202E}")
            ->and($uploaded->name)->not->toMatch('/[\x00-\x1f\x7f]|\p{Cf}/u');

        $onlyControls = app(AttachmentService::class)->uploadToChannel(
            ChannelId::from((string) $channel->getKey()),
            new UploadedFile($path, "\u{202E}\u{200B}\x01\x02", 'text/plain', null, true),
            actor: attachmentActor($actorId),
        );

        expect($onlyControls->name)->toBe('upload');
    } finally {
        @unlink($path);
    }
});

it('executes storage upload and media probing outside any database transaction', function (): void {
    $actorId = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = attachmentChannelWithMember($actorId);
    $observedLevels = [];
    $storedBlobs = [];

    $driver = new class($observedLevels, $storedBlobs) implements AddressableStorageDriver
    {
        /** @param array<string, int> $levels @param array<string, true> $blobs */
        public function __construct(private array &$levels, private array &$blobs) {}

        public function locator(string $key): string
        {
            return $key;
        }

        public function store(UploadedFile $file, string $path): string
        {
            return $path;
        }

        public function storeAt(UploadedFile $file, string $key): void
        {
            $this->levels['storeAt'] = DB::connection('testing')->transactionLevel();
            $this->blobs[$key] = true;
        }

        public function delete(string $url): bool
        {
            unset($this->blobs[$url]);

            return true;
        }

        public function temporaryUrl(string $url, int $ttlSeconds = 3600): string
        {
            return $url;
        }
    };
    DriverTesting::register(app(), 'storage', 'tx-level-probe', fn () => $driver);
    ChatomConfig::set('chatom.drivers.storage', 'tx-level-probe');

    $probe = new class($observedLevels) implements MediaProbe
    {
        /** @param array<string, int> $levels */
        public function __construct(private array &$levels) {}

        public function probe(UploadedFile $file, MediaKind $kind, MediaProbeResult $current): MediaProbeResult
        {
            $this->levels['probe'] = DB::connection('testing')->transactionLevel();

            return new MediaProbeResult(['width' => 1, 'height' => 1]);
        }
    };
    app()->instance($probe::class, $probe);
    app()->instance(MediaProbes::class, new MediaProbes(app(), [MediaKind::Image->value => $probe::class]));
    app()->forgetInstance(AttachmentService::class);

    $uploaded = app(AttachmentService::class)->uploadToChannel(
        ChannelId::from((string) $channel->getKey()),
        UploadedFile::fake()->image('off-tx.jpg'),
        actor: attachmentActor($actorId),
    );

    expect($observedLevels)->toBe(['storeAt' => 0, 'probe' => 0])
        ->and($uploaded->state)->toBe(MediaState::Validated)
        ->and($uploaded->meta)->toBe(['width' => 1, 'height' => 1])
        ->and($uploaded->url)->toBe((string) $uploaded->getKey());
});

it('rejects upload with AttachmentUploadExpired and deletes orphan blob outside tx when swept concurrently', function (): void {
    $actorId = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = attachmentChannelWithMember($actorId);
    $deletedKeys = [];
    $deleteTxLevels = [];

    $driver = new class($deletedKeys, $deleteTxLevels) implements AddressableStorageDriver
    {
        /** @param list<string> $deleted @param list<int> $levels */
        public function __construct(private array &$deleted, private array &$levels) {}

        public function locator(string $key): string
        {
            return $key;
        }

        public function store(UploadedFile $file, string $path): string
        {
            return $path;
        }

        public function storeAt(UploadedFile $file, string $key): void
        {
            // Simulate a concurrent sweep transitioning the staging row while bytes are uploading.
            Attachment::query()->where('storage_key', $key)->update(['state' => MediaState::Deleted->value]);
        }

        public function delete(string $url): bool
        {
            $this->deleted[] = $url;
            $this->levels[] = DB::connection('testing')->transactionLevel();

            return true;
        }

        public function temporaryUrl(string $url, int $ttlSeconds = 3600): string
        {
            return $url;
        }
    };
    DriverTesting::register(app(), 'storage', 'race-sweep-driver', fn () => $driver);
    ChatomConfig::set('chatom.drivers.storage', 'race-sweep-driver');
    app()->forgetInstance(AttachmentService::class);

    expect(fn () => app(AttachmentService::class)->uploadToChannel(
        ChannelId::from((string) $channel->getKey()),
        UploadedFile::fake()->image('raced.jpg'),
        actor: attachmentActor($actorId),
    ))->toThrow(MessageRejectedException::class, 'attachment_upload_expired');

    $row = Attachment::query()->sole();
    expect($row->state)->toBe(MediaState::Deleted)
        ->and($deletedKeys)->toBe([(string) $row->storage_key])
        ->and($deleteTxLevels)->toBe([0]);
});
