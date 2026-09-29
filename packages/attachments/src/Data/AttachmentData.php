<?php

declare(strict_types=1);

namespace Chatom\Attachments\Data;

use Chatom\Attachments\Enums\AttachmentType;
use Chatom\Attributes\Spi;

/**
 * Metadata of a single attachment. The binary lives behind StorageDriver; only
 * the resolved url and descriptive metadata travel through the domain.
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
final readonly class AttachmentData
{
    /**
     * @param  array<string, mixed>  $meta  width/height/duration/waveform, etc.
     */
    public function __construct(
        public AttachmentType $type,
        public string $url,
        public int $sizeBytes,
        public ?string $name = null,
        public array $meta = [],
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            type: $attributes['type'] instanceof AttachmentType
                ? $attributes['type']
                : AttachmentType::from($attributes['type']),
            url: $attributes['url'],
            sizeBytes: $attributes['size_bytes'] ?? $attributes['sizeBytes'],
            name: $attributes['name'] ?? null,
            meta: $attributes['meta'] ?? [],
        );
    }
}
