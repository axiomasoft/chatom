<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Lifecycle;

use AgenTools\Chatom\Bridge\BridgeFailure;
use stdClass;

final readonly class SourceWatermark
{
    public function __construct(public int $watermark, public bool $admitted, public bool $closed, public bool $purged) {}

    public static function fromRow(stdClass $row): self
    {
        $watermark = $row->watermark;

        if (! is_int($watermark) && (! is_string($watermark) || ! ctype_digit($watermark))) {
            throw new BridgeFailure('SOURCE_WATERMARK_INVALID');
        }

        return new self((int) $watermark, self::flag($row->admitted), self::flag($row->closed), self::flag($row->purged));
    }

    private static function flag(mixed $value): bool
    {
        return match ($value) {
            true, 1, '1' => true,
            false, 0, '0' => false,
            default => throw new BridgeFailure('SOURCE_WATERMARK_INVALID'),
        };
    }
}
