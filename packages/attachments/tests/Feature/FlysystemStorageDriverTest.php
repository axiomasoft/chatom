<?php

declare(strict_types=1);

use Chatom\Attachments\Internal\Drivers\FlysystemStorageDriver;
use Chatom\Attachments\Internal\Settings\AttachmentSettings;
use Chatom\Configuration\Testing\ChatomConfig;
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
        'attachments/2026',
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
        'attachments',
    );

    expect(Str::isUuid(basename($url)))->toBeTrue()
        ->and($url)->not->toContain('photo.png');
});

it('deletes a stored file by its url locator', function (): void {
    $driver = app(FlysystemStorageDriver::class);

    $url = $driver->store(UploadedFile::fake()->create('gone.txt', 1), 'attachments');

    $path = Str::after($url, rtrim($this->disk->url(''), '/').'/');
    $this->disk->assertExists($path);

    expect($driver->delete($url))->toBeTrue();

    $this->disk->assertMissing($path);
});

it('does not throw when deleting an unknown locator', function (): void {
    // Deleting a path that was never stored does not throw; the local Flysystem
    // adapter treats a missing object as already gone and reports success.
    expect((app(FlysystemStorageDriver::class))->delete('attachments/never-stored.bin'))->toBeTrue();

    $this->disk->assertMissing('attachments/never-stored.bin');
});

it('returns an addressable temporary url without throwing on a local disk', function (): void {
    $driver = app(FlysystemStorageDriver::class);

    $url = $driver->store(UploadedFile::fake()->create('doc.pdf', 3), 'attachments');

    $temporary = $driver->temporaryUrl($url, 120);

    // The local driver cannot sign a temporary url, so the driver degrades to the
    // plain url — callers still get a non-empty addressable string.
    expect($temporary)->toBeString()
        ->and($temporary)->not->toBe('');
});
