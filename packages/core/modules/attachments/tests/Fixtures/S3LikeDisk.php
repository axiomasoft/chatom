<?php

declare(strict_types=1);

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;

/**
 * An S3-like disk over a local adapter, without aws-sdk: like an S3 disk with no
 * `url` in its config, `url('')` fails on the empty key, while `url($key)` yields
 * a bucket-host address and temporary urls are signed.
 */
final class S3LikeDisk extends FilesystemAdapter
{
    public const string BASE = 'https://bucket.s3.example.test';

    public static function fake(string $name, string $base = self::BASE): self
    {
        $local = Storage::fake($name);
        $disk = new self($local->getDriver(), $local->getAdapter(), [...$local->getConfig(), 'url' => $base]);
        $disk->buildTemporaryUrlsUsing(
            fn (string $path): string => $base.'/'.$path.'?X-Amz-Signature=test',
        );
        Storage::set($name, $disk);

        return $disk;
    }

    public function url($path): string
    {
        if ($path === '') {
            throw new InvalidArgumentException('Key expected length >= 1');
        }

        return $this->getConfig()['url'].'/'.ltrim($path, '/');
    }
}
