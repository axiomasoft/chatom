<?php

declare(strict_types=1);

namespace Chatom\Data\Messages;

use Chatom\Content\ChatomDocument;

/**
 * Command describing an edit to an existing message.
 *
 * The canonical body is the `content` JSON document (Q5), mirroring the send
 * path: a caller may pass a structured `content` document or a plain `body`
 * string (back-compat, wrapped into a single-paragraph document by the request).
 * MessageService::edit() re-validates the document and re-derives the plaintext
 * `body` through the SAME DocumentValidator + PlainTextRenderer the send path
 * uses, then updates BOTH `content` and `body` atomically so the canonical doc
 * never desyncs from the derived plaintext.
 */
final readonly class EditMessageData
{
    /**
     * @param  ChatomDocument|null  $content  the canonical document; null on a
     *                                        plain-string edit (wrapped by the request)
     * @param  array<string, mixed>|null  $extraData  null = leave extra data untouched
     */
    public function __construct(
        public string $body,
        public ?ChatomDocument $content = null,
        public ?array $extraData = null,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function from(array $attributes): self
    {
        $content = $attributes['content'] ?? null;

        return new self(
            body: $attributes['body'],
            content: $content instanceof ChatomDocument ? $content : null,
            extraData: $attributes['extra_data'] ?? $attributes['extraData'] ?? null,
        );
    }
}
