<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Attachments\Internal\Services\AttachmentService;
use Chatom\Attachments\Internal\Settings\AttachmentSettings;
use Chatom\Attachments\Models\Attachment;
use Chatom\Capabilities\Contracts\Capabilities;
use Chatom\Channels\Contracts\ChannelSnapshotReader;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\ChatManager;
use Chatom\Configuration\Data\DriverSettings;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\DefaultSpaceProvider;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Storage\Contracts\AddressableStorageDriver;
use Chatom\Storage\Contracts\StorageDriver;
use Chatom\Storage\Enums\MediaKind;
use Chatom\Storage\Internal\MediaProbes;
use Chatom\Testkit\DriverTesting;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;

/**
 * Pins the slice "AttachmentService upload path from the RESOLVED space": the
 * upload storage-path segment is derived from the RESOLVED space's canonical
 * getId() (routed through Str::slug), NOT the raw $space request string.
 *
 * The test installs spaces on the application SpaceRegistry under an arbitrary
 * lookup key (so that key can diverge from the space's canonical getId()) and
 * resolves them through SpaceDefinitions. The stored path still uses getId().
 * It also wires:
 *   - a ChatManager whose 'storage' driver is a fake that captures the exact
 *     $path AttachmentService::pathFor() hands to StorageDriver::store();
 *   - an empty MediaProbes registry (byte-identical, enriches nothing).
 *
 * A real persisted Channel supplies the {channelId} tail of the prefix.
 */
uses(DatabaseMigrations::class);

afterEach(function (): void {
    $probe = AttachmentPathAuthorizer::$current;
    AttachmentPathAuthorizer::$current = null;

    if ($probe !== null) {
        expect($probe->authorizations)->toBe(1);
    }
});

/**
 * A StorageDriver that records the path it was asked to store under and returns
 * a deterministic locator, so a test can assert on the path prefix without a
 * real filesystem.
 */
function capturingStorageDriver(): AddressableStorageDriver
{
    return new class implements AddressableStorageDriver
    {
        public ?string $capturedPath = null;

        public function store(UploadedFile $file, string $path): string
        {
            $this->capturedPath = $path;

            return "memory://{$path}/".$file->getClientOriginalName();
        }

        public function locator(string $key): string
        {
            return 'memory://'.$key;
        }

        public function storeAt(UploadedFile $file, string $key): void
        {
            $this->capturedPath = dirname($key);
        }

        public function delete(string $url): bool
        {
            return true;
        }

        public function temporaryUrl(string $url, int $ttlSeconds = 3600): string
        {
            return $url;
        }
    };
}

function pathActor(): Actor
{
    return new class implements Actor
    {
        public function getChatomId(): string
        {
            return '01970524-0000-7000-8000-000000000093';
        }

        public function getChatomName(): string
        {
            return 'Path test actor';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

/**
 * Build an AttachmentService wired to the given spaces (keyed by their LOOKUP
 * name, which may differ from the space's canonical getId()) and a capturing
 * storage driver. Returns [service, driver] so the test can read the path.
 *
 * @param  array<string, Space>  $spacesByLookupKey
 * @return array{0: AttachmentService, 1: StorageDriver}
 */
function attachmentServiceWith(array $spacesByLookupKey): array
{
    ChatomConfig::set('chatom.drivers.storage', 'capture');
    app()->instance(SpaceRegistry::class, new SpaceRegistry(array_replace(
        app(SpaceRegistry::class)->all(),
        array_map(static fn (Space $space): Space => materializeSpaceFixture($space->tables(['channels' => app(SpaceRegistry::class)->default()->table('channels'), 'attachments' => app(SpaceRegistry::class)->default()->table('attachments')])), $spacesByLookupKey),
    )));

    $driver = capturingStorageDriver();

    $manager = new ChatManager(container: app(), drivers: app(DriverSettings::class));
    DriverTesting::register(app(), 'storage', 'capture', fn (): StorageDriver => $driver);
    // These path-only fixtures deliberately use lookup aliases and invalid canonical
    // ids that a production registry would not admit. Pin the authorization call;
    // real authorization behavior is exercised by AttachmentUploadTest.
    $authorization = new AttachmentPathAuthorizer($spacesByLookupKey, pathActor()->getChatomId());
    AttachmentPathAuthorizer::$current = $authorization;
    $service = new AttachmentService(
        manager: $manager,
        spaces: app(SpaceDefinitions::class),
        probes: new MediaProbes(app(), []),
        authorization: $authorization,
        actors: app(ActorDirectory::class),
        settings: app(AttachmentSettings::class),
        drivers: app(DriverSettings::class),
        capabilities: app(Capabilities::class),
        channels: app(ChannelSnapshotReader::class),
        transactions: app(SpaceTransactions::class),
    );

    return [$service, $driver];
}

function attachmentChannel(): Channel
{
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'name' => null,
        'created_by_type' => 'user', 'created_by_id' => 'c1acd519-2d4c-7b0f-b3fd-bf11e1a0542b',
    ]);

    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => '01970524-0000-7000-8000-000000000093',
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
    ]);

    return $channel;
}

// ===========================================================================
// 1. DEFAULT space — byte-identical prefix chatom/default/{channelId}
// ===========================================================================

it('produces the byte-identical default-space prefix', function (): void {
    $default = (new DefaultSpaceProvider)->space(new Space)->feature('attachments');

    [$service, $driver] = attachmentServiceWith(['default' => $default]);

    $channel = attachmentChannel();

    $data = $service->uploadToChannel(ChannelId::from((string) $channel->getKey()), UploadedFile::fake()->image('p.jpg'), 'default', pathActor());

    expect($data)->toBeInstanceOf(Attachment::class)
        ->and($data->type)->toBe(MediaKind::Image)
        ->and($driver->capturedPath)->toBe("chatom/default/{$channel->getKey()}");
});

it('produces the default prefix when no space is passed (null -> default)', function (): void {
    $default = (new DefaultSpaceProvider)->space(new Space)->feature('attachments');

    [$service, $driver] = attachmentServiceWith(['default' => $default]);

    $channel = attachmentChannel();

    $service->uploadToChannel(ChannelId::from((string) $channel->getKey()), UploadedFile::fake()->image('p.jpg'), actor: pathActor());

    expect($driver->capturedPath)->toBe("chatom/default/{$channel->getKey()}");
});

// ===========================================================================
// 2. RESOLVED canonical id wins over the raw request string
// ===========================================================================

it('segments by the RESOLVED canonical id, not the raw request string', function (): void {
    // Lookup key (raw request string) differs from the canonical getId():
    //   raw  "Marketing Space"  -> Str::slug -> "marketing-space"   (the OLD bug path)
    //   id   "sales"            -> Str::slug -> "sales"             (the canonical path)
    $space = (new Space)->id('sales')->feature('attachments');

    [$service, $driver] = attachmentServiceWith(['Marketing Space' => $space]);

    $channel = attachmentChannel();

    $service->uploadToChannel(ChannelId::from((string) $channel->getKey()), UploadedFile::fake()->image('p.jpg'), 'Marketing Space', pathActor());

    // The stored segment reflects the RESOLVED space's canonical id.
    expect($driver->capturedPath)->toBe('chatom/'.bin2hex('sales')."/{$channel->getKey()}")
        ->and($driver->capturedPath)->not->toContain('marketing-space');
});

it('encodes the exact mixed-case canonical id without slug collisions', function (): void {
    // Canonical id itself is not slug-clean; the segment is Str::slug(getId()).
    $space = (new Space)->id('Sales Team EU')->feature('attachments');

    [$service, $driver] = attachmentServiceWith(['whatever-raw' => $space]);

    $channel = attachmentChannel();

    $service->uploadToChannel(ChannelId::from((string) $channel->getKey()), UploadedFile::fake()->image('p.jpg'), 'whatever-raw', pathActor());

    expect($driver->capturedPath)->toBe('chatom/'.bin2hex('Sales Team EU')."/{$channel->getKey()}");
});

it('keeps raw ids distinct from the hex fallback of a colliding slug', function (string $id): void {
    $spaces = [];
    foreach (['A', 'a', '41'] as $name) {
        $spaces[$name] = (new Space)->id($name)->feature('attachments');
    }
    [$service, $driver] = attachmentServiceWith($spaces);
    $channel = attachmentChannel();
    $service->uploadToChannel(ChannelId::from((string) $channel->getKey()), UploadedFile::fake()->image('p.jpg'), $id, pathActor());

    expect($driver->capturedPath)->toBe('chatom/'.bin2hex($id).'/'.$channel->getKey());
})->with(['A', 'a', '41']);

// ===========================================================================
// 3. Empty-id guard preserved — a space whose getId() is '' maps to 'default'
// ===========================================================================

it('maps an empty canonical id to the default segment (guard preserved)', function (): void {
    // A space with an empty id() -> Str::slug('') === '' -> guarded to 'default'.
    $space = (new Space)->id('')->feature('attachments');

    [$service, $driver] = attachmentServiceWith(['blank' => $space]);

    $channel = attachmentChannel();

    $service->uploadToChannel(ChannelId::from((string) $channel->getKey()), UploadedFile::fake()->image('p.jpg'), 'blank', pathActor());

    expect($driver->capturedPath)->toBe("chatom/default/{$channel->getKey()}");
});
