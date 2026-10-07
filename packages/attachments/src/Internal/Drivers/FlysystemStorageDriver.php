<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Drivers;

use Carbon\CarbonImmutable;
use Chatom\Attachments\Internal\Settings\AttachmentSettings;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Storage\Contracts\AddressableStorageDriver;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Filesystem-backed StorageDriver over Laravel's Storage (Flysystem). Writes the
 * uploaded binary to the configured attachments disk. The persisted locator is
 * the disk-relative key (`chatom/…`) passed to {@see storeAt()}, or the public
 * url returned by {@see store()}; {@see delete()}/{@see temporaryUrl()} accept
 * either. A key is used as is; a url is accepted only when it round-trips, i.e.
 * the key taken from its `chatom/…` path suffix yields that same url on this
 * disk. The disk's base url is never probed with an empty key, which S3 disks
 * without a configured `url` reject.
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
        $path = $this->pathFromLocator($url);

        return $path !== null && $this->disk()->delete($path);
    }

    public function temporaryUrl(string $url, int $ttlSeconds = 3600): string
    {
        $disk = $this->disk();
        $path = $this->pathFromLocator($url);

        if ($path === null) {
            throw new MessageRejectedException(reason: 'attachment_locator_invalid');
        }

        if (! $disk->providesTemporaryUrls()) {
            return $disk->url($path);
        }

        return $disk->temporaryUrl(
            $path,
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
     * Resolve a persisted locator to a disk-relative key. A `chatom/…` locator is
     * the key itself; anything else must be a url this disk produces for a key.
     */
    private function pathFromLocator(string $locator): ?string
    {
        if (str_starts_with($locator, 'chatom/')) {
            return $this->safeKey(rawurldecode($locator));
        }

        $path = parse_url($locator, PHP_URL_PATH);
        $scheme = parse_url($locator, PHP_URL_SCHEME);

        if (! is_string($path) || ($scheme !== null && ! in_array(strtolower((string) $scheme), ['http', 'https'], true))) {
            return null;
        }

        $path = rawurldecode($path);
        $offset = strpos($path, '/chatom/');
        $key = $offset === false ? null : $this->safeKey(substr($path, $offset + 1));

        if ($key === null) {
            return null;
        }

        try {
            return $this->disk()->url($key) === $locator ? $key : null;
        } catch (RuntimeException|InvalidArgumentException) {
            return null;
        }
    }

    private function safeKey(string $path): ?string
    {
        if (str_contains($path, '..') || str_contains($path, '\\') || preg_match('/[\x00-\x1f\x7f]/', $path) === 1
            || str_starts_with($path, '/') || ! str_starts_with($path, 'chatom/')) {
            return null;
        }
        $segments = array_values(array_filter(explode('/', $path), static fn (string $part): bool => $part !== '' && $part !== '.'));

        return implode('/', $segments);
    }
}
