<?php

declare(strict_types=1);

namespace Chatom\Storage\Contracts;

use Chatom\Attributes\Spi;
use Illuminate\Http\UploadedFile;

/**
 * Stores stored binaries behind an abstraction (Flysystem, S3, Null). Only
 * the returned url/locator is persisted by the domain; the bytes stay here.
 */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
interface StorageDriver
{
    public function store(UploadedFile $file, string $path): string;

    public function delete(string $url): bool;

    public function temporaryUrl(string $url, int $ttlSeconds = 3600): string;
}
