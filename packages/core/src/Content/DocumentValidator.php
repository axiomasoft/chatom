<?php

declare(strict_types=1);

namespace Chatom\Content;

use Chatom\Exceptions\Messages\MessageRejectedException;

/**
 * The write-boundary gate for a chatom message document (Q6a, security canon).
 * It walks the node tree and rejects anything outside the v1 allowlist with a
 * precise per-field reason — node types, marks, link protocols and the shape of
 * an extension node. Validation is strict: a client may only SEND a document
 * built from the registered node set (unknown nodes are preserved by
 * ChatomDocument but never accepted on write).
 *
 * Stateless and dependency-free, so the ValidateContent pipe constructs it
 * directly (no container binding needed), the same way ValidateAttachments owns
 * its own rule logic.
 */
final class DocumentValidator
{
    /**
     * Block-level node types permitted at the document root and as block
     * children. `extension` is block-or-inline, validated by shape (see below).
     */
    private const BLOCK_NODES = ['paragraph', 'extension'];

    /**
     * Inline node types permitted inside a block's content array.
     */
    private const INLINE_NODES = ['text', 'mention', 'link', 'emoji', 'extension'];

    /**
     * Inline marks permitted on a `text` node.
     */
    private const ALLOWED_MARKS = ['bold', 'italic', 'code'];

    /**
     * URL schemes a `link` node may target. Anything else (javascript:, data:,
     * file:, …) is rejected at the write boundary — never rendered.
     */
    private const ALLOWED_LINK_PROTOCOLS = ['http', 'https', 'mailto'];

    /**
     * Validate the whole document, throwing MessageRejectedException on the first
     * violation. A valid document passes silently.
     */
    public function validate(ChatomDocument $document): void
    {
        if ($document->schemaVersion > ChatomDocument::SCHEMA_VERSION) {
            $this->reject(
                detail: 'unsupported_schema_version',
                message: "Unsupported chatom document schemaVersion [{$document->schemaVersion}].",
            );
        }

        foreach ($document->content as $node) {
            $this->validateBlockNode(node: $node);
        }
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function validateBlockNode(array $node): void
    {
        $type = $this->nodeType(node: $node);

        if (! in_array($type, self::BLOCK_NODES, strict: true)) {
            $this->reject(detail: "block_node_not_allowed:{$type}", message: "Block node [{$type}] is not allowed.");
        }

        if ($type === 'extension') {
            $this->validateExtensionNode(node: $node);

            return;
        }

        // paragraph — its content array holds inline nodes only.
        foreach ($this->childNodes(node: $node) as $child) {
            $this->validateInlineNode(node: $child);
        }
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function validateInlineNode(array $node): void
    {
        $type = $this->nodeType(node: $node);

        if (! in_array($type, self::INLINE_NODES, strict: true)) {
            $this->reject(detail: "inline_node_not_allowed:{$type}", message: "Inline node [{$type}] is not allowed.");
        }

        match ($type) {
            'text' => $this->validateTextNode(node: $node),
            'mention' => $this->validateMentionNode(node: $node),
            'link' => $this->validateLinkNode(node: $node),
            'emoji' => $this->validateEmojiNode(node: $node),
            default => $this->validateExtensionNode(node: $node),
        };
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function validateTextNode(array $node): void
    {
        if (! is_string($node['text'] ?? null)) {
            $this->reject(detail: 'text_node_missing_text', message: 'A text node requires a string "text".');
        }

        $marks = $node['marks'] ?? [];

        if (! is_array($marks)) {
            $this->reject(detail: 'text_node_invalid_marks', message: 'A text node "marks" must be a list.');
        }

        foreach ($marks as $mark) {
            $markType = is_array($mark) ? ($mark['type'] ?? null) : null;

            if (! is_string($markType) || ! in_array($markType, self::ALLOWED_MARKS, strict: true)) {
                $this->reject(
                    detail: 'text_node_mark_not_allowed',
                    message: 'A text node mark must be one of: bold, italic, code.',
                );
            }
        }
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function validateMentionNode(array $node): void
    {
        $userId = $this->attrs(node: $node)['userId'] ?? null;

        if (! is_string($userId) && ! is_int($userId)) {
            $this->reject(
                detail: 'mention_missing_user_id',
                message: 'A mention node requires attrs.userId.',
            );
        }
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function validateLinkNode(array $node): void
    {
        $href = $this->attrs(node: $node)['href'] ?? null;

        if (! is_string($href) || $href === '') {
            $this->reject(detail: 'link_missing_href', message: 'A link node requires attrs.href.');
        }

        $scheme = strtolower((string) parse_url($href, PHP_URL_SCHEME));

        if (! in_array($scheme, self::ALLOWED_LINK_PROTOCOLS, strict: true)) {
            $this->reject(
                detail: "link_protocol_not_allowed:{$scheme}",
                message: "Link protocol [{$scheme}] is not allowed; use http, https or mailto.",
            );
        }
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function validateEmojiNode(array $node): void
    {
        $emoji = $this->attrs(node: $node)['emoji'] ?? null;
        $shortcode = $this->attrs(node: $node)['shortcode'] ?? null;

        if (! is_string($emoji) && ! is_string($shortcode)) {
            $this->reject(
                detail: 'emoji_missing_value',
                message: 'An emoji node requires attrs.emoji or attrs.shortcode.',
            );
        }
    }

    /**
     * Validate the SHAPE of an `extension` node only. The slug allowlist (a doc
     * may only carry registered extension slugs) and the per-payload rules() are
     * wired by the ExtensionRegistry; here unknown slugs are allowed-but-opaque.
     *
     * TODO(slice-3): feed the ExtensionRegistry allowlist in here so a doc may
     * only contain registered extension slugs and each payload runs its rules().
     *
     * @param  array<string, mixed>  $node
     */
    private function validateExtensionNode(array $node): void
    {
        $attrs = $this->attrs(node: $node);

        $ext = $attrs['ext'] ?? null;

        if (! is_string($ext) || $ext === '') {
            $this->reject(detail: 'extension_missing_ext', message: 'An extension node requires attrs.ext.');
        }

        $instanceId = $attrs['instanceId'] ?? null;

        if (! is_string($instanceId) || $instanceId === '') {
            $this->reject(
                detail: 'extension_missing_instance_id',
                message: 'An extension node requires attrs.instanceId.',
            );
        }

        $version = $attrs['version'] ?? null;

        if (! is_int($version)) {
            $this->reject(detail: 'extension_missing_version', message: 'An extension node requires an integer attrs.version.');
        }

        if (array_key_exists('data', $attrs) && ! is_array($attrs['data'])) {
            $this->reject(detail: 'extension_invalid_data', message: 'An extension node attrs.data must be an object.');
        }

        $fallbackText = $attrs['fallbackText'] ?? null;

        if (! is_string($fallbackText) || $fallbackText === '') {
            $this->reject(
                detail: 'extension_missing_fallback_text',
                message: 'An extension node requires a non-empty attrs.fallbackText.',
            );
        }

        if (array_key_exists('source', $attrs) && ! is_array($attrs['source'])) {
            $this->reject(detail: 'extension_invalid_source', message: 'An extension node attrs.source must be an object.');
        }
    }

    /**
     * The node's declared type, or '' when absent — surfaced as a rejection by
     * the allowlist check rather than silently skipped.
     *
     * @param  array<string, mixed>  $node
     */
    private function nodeType(array $node): string
    {
        $type = $node['type'] ?? null;

        return is_string($type) ? $type : '';
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function attrs(array $node): array
    {
        /** @var array<string, mixed> $attrs */
        $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];

        return $attrs;
    }

    /**
     * The node's child content, each entry coerced to an array node. A non-list
     * content is rejected.
     *
     * @param  array<string, mixed>  $node
     * @return array<int, array<string, mixed>>
     */
    private function childNodes(array $node): array
    {
        if (! array_key_exists('content', $node)) {
            return [];
        }

        if (! is_array($node['content'])) {
            $this->reject(detail: 'node_invalid_content', message: 'A node "content" must be a list of child nodes.');
        }

        /** @var array<int, array<string, mixed>> $children */
        $children = [];

        /** @var mixed $child */
        foreach ($node['content'] as $child) {
            if (! is_array($child)) {
                $this->reject(detail: 'node_invalid_child', message: 'Each child node must be an object.');
            }

            /** @var array<string, mixed> $child */
            $children[] = $child;
        }

        return $children;
    }

    /**
     * @return never
     */
    private function reject(string $detail, string $message): void
    {
        throw new MessageRejectedException(reason: "content_invalid:{$detail}", message: $message);
    }
}
