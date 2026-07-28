<?php

declare(strict_types=1);

use Chatom\ChatManager;
use Chatom\Contracts\Drivers\StorageDriver;
use Chatom\Data\Attachments\AttachmentData;
use Chatom\Enums\Attachments\AttachmentType;
use Chatom\Models\Channels\Channel;
use Chatom\Panels\DefaultChatPanel;
use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Chatom\Services\Attachments\AttachmentService;
use Chatom\Support\Attachments\NullAttachmentProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
uses(RefreshDatabase::class);

/**
 * A StorageDriver that records the path it was asked to store under and returns
 * a deterministic locator, so a test can assert on the path prefix without a
 * real filesystem.
 */
function capturingStorageDriver(): StorageDriver
{
    return new class implements StorageDriver
    {
        public ?string $capturedPath = null;

        public function store(UploadedFile $file, string $path): string
        {
            $this->capturedPath = $path;

            return "memory://{$path}/".$file->getClientOriginalName();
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
    );

    return [$service, $driver];
}

function attachmentChannel(): Channel
{
    return Channel::query()->create([
        'type' => 'messaging',
        'name' => null,
        'created_by' => 'c1acd519-2d4c-7b0f-b3fd-bf11e1a0542b',
    ]);
}

// ===========================================================================
// 1. DEFAULT panel — byte-identical prefix chatom/default/{channelId}
// ===========================================================================

it('produces the byte-identical default-panel prefix', function (): void {
    $default = (new DefaultChatPanel)->resolve();

    [$service, $driver] = attachmentServiceWith(['default' => $default]);

    $channel = attachmentChannel();

    $data = $service->upload($channel, UploadedFile::fake()->image('p.jpg'), 'default');

    expect($data)->toBeInstanceOf(AttachmentData::class)
        ->and($data->type)->toBe(AttachmentType::Image)
        ->and($driver->capturedPath)->toBe("chatom/default/{$channel->getKey()}");
});

it('produces the default prefix when no panel is passed (null -> default)', function (): void {
    $default = (new DefaultChatPanel)->resolve();

    [$service, $driver] = attachmentServiceWith(['default' => $default]);

    $channel = attachmentChannel();

    $service->upload($channel, UploadedFile::fake()->image('p.jpg'));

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

    $service->upload($channel, UploadedFile::fake()->image('p.jpg'), 'Marketing Panel');

    // The stored segment reflects the RESOLVED panel's canonical id.
    expect($driver->capturedPath)->toBe("chatom/sales/{$channel->getKey()}")
        ->and($driver->capturedPath)->not->toContain('marketing-panel');
});

it('slugs a mixed-case/whitespace canonical id via panelSegment', function (): void {
    // Canonical id itself is not slug-clean; the segment is Str::slug(getId()).
    $panel = (new Panel)->id('Sales Team EU');

    [$service, $driver] = attachmentServiceWith(['whatever-raw' => $panel]);

    $channel = attachmentChannel();

    $service->upload($channel, UploadedFile::fake()->image('p.jpg'), 'whatever-raw');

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

    $service->upload($channel, UploadedFile::fake()->image('p.jpg'), 'blank');

    expect($driver->capturedPath)->toBe("chatom/default/{$channel->getKey()}");
});
