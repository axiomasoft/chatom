<?php

declare(strict_types=1);

use Chatom\Attachments\Internal\Drivers\FlysystemStorageDriver;
use Chatom\Attachments\Internal\Services\AttachmentsSignedUrlCheck;
use Chatom\Attachments\Internal\Settings\AttachmentSettings;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Diagnostics\Enums\Severity;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Drives the real Flysystem-backed StorageDriver against a faked disk (no live
 * S3/cloud): store writes the binary and returns its url locator, delete reverses
 * the locator back to a path and removes the bytes, temporaryUrl degrades to the
 * plain url on the local driver. The configured attachments disk is the seam, so
 * each test pins chatom-attachments.disk to a faked disk.
 */
beforeEach(function (): void {
    ChatomConfig::set('chatom-attachments.disk', 'attachments-test');

    $this->disk = Storage::fake('attachments-test');
});

it('reads the disk to write to from the chatom attachments config', function (): void {
    expect(app(AttachmentSettings::class)->disk)->toBe('attachments-test');
});

it('stores an uploaded file on the configured disk and returns its url locator', function (): void {
    $url = (app(FlysystemStorageDriver::class))->store(
        UploadedFile::fake()->create('invoice.pdf', 12),
        'chatom/attachments/2026',
    );

    expect($url)->toBeString()
        ->and($url)->not->toBe('');

    // The returned locator is the disk url; reversing it to a path must point at
    // an existing object on the faked disk.
    $path = Str::after($url, rtrim($this->disk->url(''), '/').'/');

    $this->disk->assertExists($path);
});

it('uses an opaque stored name independent of the uploaded filename', function (): void {
    $url = (app(FlysystemStorageDriver::class))->store(
        UploadedFile::fake()->create('photo.png', 4),
        'chatom/attachments',
    );

    expect(Str::isUuid(basename($url)))->toBeTrue()
        ->and($url)->not->toContain('photo.png');
});

it('deletes a stored file by its url locator', function (): void {
    $driver = app(FlysystemStorageDriver::class);

    $url = $driver->store(UploadedFile::fake()->create('gone.txt', 1), 'chatom/attachments');

    $path = Str::after($url, rtrim($this->disk->url(''), '/').'/');
    $this->disk->assertExists($path);

    expect($driver->delete($url))->toBeTrue();

    $this->disk->assertMissing($path);
});

it('does not throw when deleting an unknown locator', function (): void {
    // Deleting a path that was never stored does not throw; the local Flysystem
    // adapter treats a missing object as already gone and reports success.
    expect((app(FlysystemStorageDriver::class))->delete('chatom/attachments/never-stored.bin'))->toBeTrue();

    $this->disk->assertMissing('chatom/attachments/never-stored.bin');
});

it('returns an addressable temporary url without throwing on a local disk', function (): void {
    $driver = app(FlysystemStorageDriver::class);

    $url = $driver->store(UploadedFile::fake()->create('doc.pdf', 3), 'chatom/attachments');

    $temporary = $driver->temporaryUrl($url, 120);

    // The local driver cannot sign a temporary url, so the driver degrades to the
    // plain url — callers still get a non-empty addressable string.
    expect($temporary)->toBeString()
        ->and($temporary)->not->toBe('');
});

it('refuses hostile locators for deletion and URL generation', function (string $locator): void {
    $this->disk->put('system/keep', 'private');
    $driver = app(FlysystemStorageDriver::class);
    expect($driver->delete($locator))->toBeFalse()
        ->and(fn () => $driver->temporaryUrl($locator))->toThrow(MessageRejectedException::class, 'attachment_locator_invalid');
    $this->disk->assertExists('system/keep');
})->with([
    'chatom/../system/keep', 'chatom/x/../../system/keep', "chatom/x\0/y",
    '/chatom/x', 'system/keep', 'chatom\\..\\system\\keep', 'chatom/%2e%2e/system/keep',
    '/storageevil/chatom/x', 'https://foreign.test/chatom/x',
]);

it('reports unsigned attachment disks as a doctor warning', function (): void {
    $disk = Storage::build(['driver' => 'local', 'root' => storage_path('framework/testing/disks/attachments-test'), 'serve' => false]);
    Storage::set('attachments-test', $disk);
    [$findings, $facts] = app(AttachmentsSignedUrlCheck::class)
        ->slice(app(SpaceDefinitions::class)->get(SpaceId::from('default')));
    expect($facts)->toBe(['signed_urls' => false])->and($findings[0]->severity)->toBe(Severity::Warning);
    $disk->buildTemporaryUrlsUsing(static fn (): string => 'https://signed.test/path');
    [$findings, $facts] = app(AttachmentsSignedUrlCheck::class)
        ->slice(app(SpaceDefinitions::class)->get(SpaceId::from('default')));
    expect($facts)->toBe(['signed_urls' => true])->and($findings)->toBe([]);
});

describe('on an S3-like disk whose url("") fails', function (): void {
    beforeEach(function (): void {
        ChatomConfig::set('chatom-attachments.disk', 's3-like-test');

        $this->s3 = S3LikeDisk::fake('s3-like-test');
        $this->key = 'chatom/default/c1/a1';
        $this->s3->put($this->key, 'blob');
    });

    it('deletes a blob by its disk-relative key', function (): void {
        expect(app(FlysystemStorageDriver::class)->delete($this->key))->toBeTrue();

        $this->s3->assertMissing($this->key);
    });

    it('deletes a blob by its own url locator after a round trip check', function (): void {
        $driver = app(FlysystemStorageDriver::class);

        expect($driver->delete($driver->locator($this->key)))->toBeTrue();

        $this->s3->assertMissing($this->key);
    });

    it('signs a temporary url for a key without probing url("")', function (): void {
        $url = app(FlysystemStorageDriver::class)->temporaryUrl($this->key, 120);

        expect($url)->toBe(S3LikeDisk::BASE.'/'.$this->key.'?X-Amz-Signature=test');
    });

    it('refuses locators that do not round-trip to this disk', function (string $locator): void {
        $this->s3->put('system/keep', 'private');
        $driver = app(FlysystemStorageDriver::class);

        expect($driver->delete($locator))->toBeFalse()
            ->and(fn () => $driver->temporaryUrl($locator))->toThrow(MessageRejectedException::class, 'attachment_locator_invalid');

        $this->s3->assertExists($this->key);
        $this->s3->assertExists('system/keep');
    })->with([
        'foreign origin' => 'https://evil.test/chatom/default/c1/a1',
        'other prefix' => S3LikeDisk::BASE.'/system/keep',
        'dot segments' => S3LikeDisk::BASE.'/chatom/../system/keep',
        'encoded dot segments' => S3LikeDisk::BASE.'/chatom/%2e%2e/system/keep',
        'empty path' => S3LikeDisk::BASE,
        'bare origin slash' => S3LikeDisk::BASE.'/',
        'relative traversal' => 'chatom/../system/keep',
    ]);
});

it('round-trips keys and URLs when local CDN or S3 bases contain chatom segments', function (string $base, bool $signed, string $kind): void {
    $disk = $signed ? S3LikeDisk::fake('attachments-test', $base)
        : Storage::build(['driver' => 'local', 'root' => storage_path('framework/testing/disks/attachments-test'), 'url' => $base, 'serve' => false]);
    Storage::set('attachments-test', $disk);
    $driver = app(FlysystemStorageDriver::class);
    $key = 'chatom/default/c1/a1';
    $foreign = 'chatom/storage/'.$key;
    $disk->put($key, 'owned');
    $disk->put($foreign, 'foreign');
    $locator = $kind === 'key' ? $key : $driver->locator($key);
    expect($driver->temporaryUrl($locator))->toBe($base.'/'.$key.($signed ? '?X-Amz-Signature=test' : ''))
        ->and($driver->delete($locator))->toBeTrue();
    expect($disk->exists($key))->toBeFalse()->and($disk->get($foreign))->toBe('foreign');
})->with([
    ['https://example.test/chatom/storage', false, 'url'],
    ['https://example.test/chatom/storage/chatom/assets', false, 'url'],
    ['https://cdn.test/bucket/chatom/chatom/storage', false, 'url'],
    ['https://bucket.s3.example.test/chatom/storage', true, 'url'],
    ['https://bucket.s3.example.test/chatom/storage/chatom/assets', true, 'url'],
    ['https://example.test/storage', false, 'url'],
    ['https://example.test/chatom/storage', false, 'key'],
    ['https://bucket.s3.example.test/chatom/chatom', true, 'key'],
]);

it('preserves every blob on hostile nested-base locators', function (string $suffix): void {
    $base = 'https://cdn.test/chatom/storage/chatom/assets';
    $disk = S3LikeDisk::fake('attachments-test', $base);
    $key = 'chatom/default/c1/a1';
    $disk->put($key, 'owned');
    $disk->put('system/keep', 'foreign');
    $locator = str_replace('{base}', $base, $suffix);
    $driver = app(FlysystemStorageDriver::class);
    expect($driver->delete($locator))->toBeFalse()
        ->and(fn () => $driver->temporaryUrl($locator))->toThrow(MessageRejectedException::class, 'attachment_locator_invalid')
        ->and($disk->get($key))->toBe('owned')->and($disk->get('system/keep'))->toBe('foreign');
})->with([
    'https://hostile.test/chatom/storage/chatom/assets/chatom/default/c1/a1',
    '{base}/chatom/../system/keep', '{base}/chatom/%2e%2e/system/keep',
    '{base}/chatom/%252e%252e/system/keep', '{base}/%63hatom/default/c1/a1',
    '{base}/chatom/default%2fc1/a1', '{base}/chatom/default%5cc1/a1',
    '{base}/chatom/default%00/c1/a1', "{base}/chatom/default\n/c1/a1",
    '{base}/chatom/default\\c1/a1', 'chatom/%64efault/c1/a1',
]);

it('refuses an ambiguous URL when distinct safe suffix keys round-trip to it', function (): void {
    $local = Storage::fake('attachments-test');
    $disk = new class($local->getDriver(), $local->getAdapter(), $local->getConfig()) extends FilesystemAdapter
    {
        public function url($path): string
        {
            return 'https://cdn.test/chatom/base/chatom/default/c1/a1';
        }
    };
    Storage::set('attachments-test', $disk);
    $disk->put('chatom/default/c1/a1', 'owned');
    $disk->put('chatom/base/chatom/default/c1/a1', 'foreign');
    $driver = app(FlysystemStorageDriver::class);
    $locator = $disk->url('chatom/default/c1/a1');
    expect($driver->delete($locator))->toBeFalse()
        ->and(fn () => $driver->temporaryUrl($locator))->toThrow(MessageRejectedException::class, 'attachment_locator_invalid')
        ->and($disk->get('chatom/default/c1/a1'))->toBe('owned')
        ->and($disk->get('chatom/base/chatom/default/c1/a1'))->toBe('foreign');
});

it('passes ContentDisposition=attachment for non-raster uploads and omits it for safe raster images', function (): void {
    $local = Storage::fake('attachments-test');
    $captured = [];
    $disk = new class($local->getDriver(), $local->getAdapter(), $local->getConfig(), $captured) extends FilesystemAdapter
    {
        /** @param array<int, mixed> $captured */
        public function __construct(mixed $driver, mixed $adapter, array $config, private array &$captured)
        {
            parent::__construct($driver, $adapter, $config);
        }

        public function putFileAs($path, $file, $name = null, $options = []): false|string
        {
            $this->captured[] = $options;

            return parent::putFileAs($path, $file, $name, $options);
        }
    };
    Storage::set('attachments-test', $disk);

    $driver = app(FlysystemStorageDriver::class);
    $driver->storeAt(UploadedFile::fake()->createWithContent('doc.txt', 'hello'), 'chatom/default/c1/doc');

    $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
    $driver->storeAt(UploadedFile::fake()->createWithContent('pixel.png', (string) $pngBytes), 'chatom/default/c1/img');

    expect($captured)->toBe([
        ['ContentDisposition' => 'attachment'],
        [],
    ]);
});
