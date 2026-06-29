<?php

declare(strict_types=1);

namespace Chatom\Contracts\Drivers;

use Illuminate\Http\UploadedFile;

/**
 * Stores attachment binaries behind an abstraction (Flysystem, S3, Null). Only
 * the returned url/locator is persisted by the domain; the bytes stay here.
 */
interface StorageDriver
{
    public function store(UploadedFile $file, string $path): string;

    public function delete(string $url): bool;

    public function temporaryUrl(string $url, int $ttlSeconds = 3600): string;
}
