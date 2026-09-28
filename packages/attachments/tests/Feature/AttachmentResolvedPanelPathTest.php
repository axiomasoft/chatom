<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Chatable;
use Chatom\Attachments\Enums\AttachmentType;
use Chatom\Attachments\Internal\Services\AttachmentService;
use Chatom\Attachments\Internal\Services\NullAttachmentProbe;
use Chatom\Attachments\Models\Attachment;
use Chatom\Authorization\Policies\PanelPolicyResolver;
use Chatom\Channels\Models\Channel;
use Chatom\ChatManager;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Spaces\DefaultChatPanel;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelRegistry;
use Chatom\Storage\Contracts\AddressableStorageDriver;
use Chatom\Storage\Contracts\StorageDriver;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;

/**
 * Pins the slice "AttachmentService upload path from the RESOLVED panel": the
 * upload storage-path segment is derived from the RESOLVED panel's canonical
 * getId() (routed through Str::slug), NOT the raw $panel request string.
 *
 * The test constructs AttachmentService directly (Unit-of-service) with:
 *   - a real PanelRegistry into which we inject panels under an arbitrary raw
 *     key (so the lookup key can DIVERGE from the panel's canonical getId());
 *   - a ChatManager whose 'storage' driver is a fake that captures the exact
 *     $path AttachmentService::pathFor() hands to StorageDriver::store();
 *   - the NullAttachmentProbe (byte-identical, enriches nothing).
 *
 * A real persisted Channel supplies the {channelId} tail of the prefix.
 */
uses(DatabaseMigrations::class);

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

function pathActor(): Chatable
{
    return new class implements Chatable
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
 * Build an AttachmentService wired to the given panels (keyed by their LOOKUP
 * name, which may differ from the panel's canonical getId()) and a capturing
 * storage driver. Returns [service, driver] so the test can read the path.
 *
 * @param  array<string, Panel>  $panelsByLookupKey
 * @return array{0: AttachmentService, 1: StorageDriver}
 */
function attachmentServiceWith(array $panelsByLookupKey): array
{
    $registry = new PanelRegistry;

    // Inject under the arbitrary lookup key so raw request name can diverge from
    // the panel's canonical getId() (PanelRegistry::register() would otherwise
    // re-key by getId(), collapsing the divergence we want to prove).
    $property = new ReflectionProperty(PanelRegistry::class, 'panels');
    $property->setValue($registry, $panelsByLookupKey);

    $driver = capturingStorageDriver();

    $manager = new ChatManager(app());
    $manager->extend('storage', 'capture', fn (): StorageDriver => $driver);
    config()->set('chatom.drivers.storage', 'capture');

    $service = new AttachmentService(
        manager: $manager,
        panels: $registry,
        probe: new NullAttachmentProbe,
        policies: app(PanelPolicyResolver::class),
    );

    return [$service, $driver];
}

function attachmentChannel(): Channel
{
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'name' => null,
        'created_by' => 'c1acd519-2d4c-7b0f-b3fd-bf11e1a0542b',
    ]);

    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'user_id' => '01970524-0000-7000-8000-000000000093',
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
    ]);

    return $channel;
}

// ===========================================================================
// 1. DEFAULT panel — byte-identical prefix chatom/default/{channelId}
// ===========================================================================

it('produces the byte-identical default-panel prefix', function (): void {
    $default = (new DefaultChatPanel)->resolve();

    [$service, $driver] = attachmentServiceWith(['default' => $default]);

    $channel = attachmentChannel();

    $data = $service->upload($channel, UploadedFile::fake()->image('p.jpg'), 'default', pathActor());

    expect($data)->toBeInstanceOf(Attachment::class)
        ->and($data->type)->toBe(AttachmentType::Image)
        ->and($driver->capturedPath)->toBe("chatom/default/{$channel->getKey()}");
});

it('produces the default prefix when no panel is passed (null -> default)', function (): void {
    $default = (new DefaultChatPanel)->resolve();

    [$service, $driver] = attachmentServiceWith(['default' => $default]);

    $channel = attachmentChannel();

    $service->upload($channel, UploadedFile::fake()->image('p.jpg'), actor: pathActor());

    expect($driver->capturedPath)->toBe("chatom/default/{$channel->getKey()}");
});

// ===========================================================================
// 2. RESOLVED canonical id wins over the raw request string
// ===========================================================================

it('segments by the RESOLVED canonical id, not the raw request string', function (): void {
    // Lookup key (raw request string) differs from the canonical getId():
    //   raw  "Marketing Panel"  -> Str::slug -> "marketing-panel"   (the OLD bug path)
    //   id   "sales"            -> Str::slug -> "sales"             (the canonical path)
    $panel = (new Panel)->id('sales');

    [$service, $driver] = attachmentServiceWith(['Marketing Panel' => $panel]);

    $channel = attachmentChannel();

    $service->upload($channel, UploadedFile::fake()->image('p.jpg'), 'Marketing Panel', pathActor());

    // The stored segment reflects the RESOLVED panel's canonical id.
    expect($driver->capturedPath)->toBe("chatom/sales/{$channel->getKey()}")
        ->and($driver->capturedPath)->not->toContain('marketing-panel');
});

it('slugs a mixed-case/whitespace canonical id via panelSegment', function (): void {
    // Canonical id itself is not slug-clean; the segment is Str::slug(getId()).
    $panel = (new Panel)->id('Sales Team EU');

    [$service, $driver] = attachmentServiceWith(['whatever-raw' => $panel]);

    $channel = attachmentChannel();

    $service->upload($channel, UploadedFile::fake()->image('p.jpg'), 'whatever-raw', pathActor());

    expect($driver->capturedPath)->toBe("chatom/sales-team-eu/{$channel->getKey()}");
});

// ===========================================================================
// 3. Empty-id guard preserved — a panel whose getId() is '' maps to 'default'
// ===========================================================================

it('maps an empty canonical id to the default segment (guard preserved)', function (): void {
    // A panel with an empty id() -> Str::slug('') === '' -> guarded to 'default'.
    $panel = (new Panel)->id('');

    [$service, $driver] = attachmentServiceWith(['blank' => $panel]);

    $channel = attachmentChannel();

    $service->upload($channel, UploadedFile::fake()->image('p.jpg'), 'blank', pathActor());

    expect($driver->capturedPath)->toBe("chatom/default/{$channel->getKey()}");
});
