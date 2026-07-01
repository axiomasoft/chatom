<?php

declare(strict_types=1);

namespace Chatom\Drivers\Storage;

use Carbon\CarbonImmutable;
use Chatom\Contracts\Drivers\StorageDriver;
use Chatom\Support\Config;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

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
final class FlysystemStorageDriver implements StorageDriver
{
    public function store(UploadedFile $file, string $path): string
    {
        $disk = $this->disk();

        $stored = $disk->putFileAs(
            $path,
            $file,
            $this->fileName(file: $file),
        );

        return $disk->url($stored);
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
        $disk = Storage::disk(Config::attachmentsDisk());

        // FilesystemAdapter carries url/temporaryUrl/providesTemporaryUrls; the
        // base Filesystem contract does not. Every standard disk resolves to it.
        /** @var FilesystemAdapter $disk */
        return $disk;
    }

    /**
     * A collision-resistant filename that keeps the original extension. We never
     * trust the client-supplied name for the stored path (only the visible name,
     * persisted separately as Attachment.name).
     */
    private function fileName(UploadedFile $file): string
    {
        $extension = $file->getClientOriginalExtension();

        $name = (string) Str::uuid();

        return $extension === '' ? $name : "{$name}.{$extension}";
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
