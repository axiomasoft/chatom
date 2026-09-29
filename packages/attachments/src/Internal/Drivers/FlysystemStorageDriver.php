<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Drivers;

use Carbon\CarbonImmutable;
use Chatom\Attachments\Internal\Settings\AttachmentSettings;
use Chatom\Storage\Contracts\AddressableStorageDriver;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Filesystem-backed StorageDriver over Laravel's Storage (Flysystem). Writes the
 * uploaded binary to the configured attachments disk and returns its public url
 * as the persisted locator; {@see delete()}/{@see temporaryUrl()} reverse the
 * url back to a disk-relative path before operating on it.
 *
 * The disk is config-driven (chatom.attachments.disk), so the same code targets
 * local, S3, or any Flysystem adapter — the application decides where bytes live.
 * temporaryUrl() degrades to the plain url on disks that cannot sign one (e.g.
 * the local driver), so callers always get an addressable string.
 */
final class FlysystemStorageDriver implements AddressableStorageDriver
{
    public function __construct(private readonly AttachmentSettings $settings) {}

    public function store(UploadedFile $file, string $path): string
    {
        $key = trim($path, '/').'/'.$this->fileName();
        $this->storeAt($file, $key);

        return $this->locator($key);
    }

    public function locator(string $key): string
    {
        return $this->disk()->url($key);
    }

    public function storeAt(UploadedFile $file, string $key): void
    {
        if (! $this->disk()->putFileAs(dirname($key), $file, basename($key))) {
            throw new RuntimeException('Unable to persist the attachment blob.');
        }
    }

    public function delete(string $url): bool
    {
        return $this->disk()->delete($this->pathFromUrl(url: $url));
    }

    public function temporaryUrl(string $url, int $ttlSeconds = 3600): string
    {
        $disk = $this->disk();

        if (! $disk->providesTemporaryUrls()) {
            return $url;
        }

        return $disk->temporaryUrl(
            $this->pathFromUrl(url: $url),
            CarbonImmutable::now()->addSeconds($ttlSeconds),
        );
    }

    private function disk(): FilesystemAdapter
    {
        /** @var Filesystem $disk */
        $disk = Storage::disk($this->settings->disk);

        // FilesystemAdapter carries url/temporaryUrl/providesTemporaryUrls; the
        // base Filesystem contract does not. Every standard disk resolves to it.
        /** @var FilesystemAdapter $disk */
        return $disk;
    }

    /**
     * Use an opaque collision-resistant filename. The client-supplied name is
     * persisted separately as Attachment.name and never enters the stored path.
     */
    private function fileName(): string
    {
        return (string) Str::uuid();
    }

    /**
     * Reverse the public url back to a disk-relative path. Strips this disk's url
     * base when the locator is one of its urls; otherwise treats the locator as a
     * raw path (so an already-relative locator still resolves).
     */
    private function pathFromUrl(string $url): string
    {
        $base = rtrim($this->disk()->url(''), '/');

        if ($base !== '' && str_starts_with($url, $base)) {
            return ltrim(Str::after($url, $base), '/');
        }

        return ltrim($url, '/');
    }
}
