<?php

declare(strict_types=1);

namespace Chatom\Bench\Dataset;

/** Seeded ids with a UUIDv7 layout, so B-tree locality matches real uuid7 keys and every run produces the same ids. */
final class DeterministicId
{
    private const int EPOCH_MS = 1767225600000; // 2026-01-01T00:00:00Z

    /** 48-bit ms timestamp (epoch + n), version 7, variant 10, 74 bits from sha1(seed|kind|n). */
    public static function uuid7(int $seed, string $kind, int $n): string
    {
        $ms = self::EPOCH_MS + $n;
        $hash = sha1($seed.'|'.$kind.'|'.$n);
        $hex = str_pad(dechex($ms), 12, '0', STR_PAD_LEFT)
            .'7'.substr($hash, 0, 3)
            .dechex(8 | (hexdec($hash[3]) & 0x3)).substr($hash, 4, 3)
            .substr($hash, 7, 12);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20, 12);
    }
}
