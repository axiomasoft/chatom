<?php

declare(strict_types=1);

namespace Chatom\Data\Messages;

/**
 * Command describing an edit to an existing message.
 */
final readonly class EditMessageData
{
    /**
     * @param  array<string, mixed>|null  $extraData  null = leave extra data untouched
     */
    public function __construct(
        public string $body,
        public ?array $extraData = null,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function from(array $attributes): self
    {
        return new self(
            body: $attributes['body'],
            extraData: $attributes['extra_data'] ?? $attributes['extraData'] ?? null,
        );
    }
}
