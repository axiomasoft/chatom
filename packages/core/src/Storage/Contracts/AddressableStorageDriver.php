<?php

declare(strict_types=1);

namespace Chatom\Storage\Contracts;

use Chatom\Attributes\Spi;
use Illuminate\Http\UploadedFile;

/**
 * A driver that can reserve a durable locator before writing bytes. Uploads
 * require this seam so a crashed process leaves a discoverable cleanup target.
 */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
interface AddressableStorageDriver extends StorageDriver
{
    public function locator(string $key): string;

    public function storeAt(UploadedFile $file, string $key): void;
}
