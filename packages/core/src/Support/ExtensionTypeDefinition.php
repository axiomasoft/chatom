<?php

declare(strict_types=1);

namespace Chatom\Support;

use Chatom\Contracts\Extensions\ExtensionHandler;
use Chatom\Contracts\Extensions\ExtensionPayload;
use Chatom\Exceptions\Extensions\InvalidExtensionDefinitionException;

/**
 * Behaviour-and-policy value object for one extension kind (ADR, Part A1),
 * mirroring ChannelTypeDefinition: a `final readonly` VO holding only cheap,
 * synchronous, app-global facts about a node type — its slug, version, payload
 * contract, where its state is stored, how a shared source is referenced, and
 * (interactive kinds) the handler that owns its action round-trip.
 *
 * Like ChannelTypeDefinition it is config-cache safe: every field is a scalar or
 * a class-string, hydrated through fromArray() from the `extensions` config block.
 * The slug format (`vendor.kind`) and the enum-ish fields are guarded at
 * construction so a malformed definition fails fast at boot.
 */
final readonly class ExtensionTypeDefinition
{
    /**
     * State lives in a per-kind typed child table (Slice 4) keyed by instanceId.
     */
    public const STORAGE_CHILD_TABLE = 'child_table';

    /**
     * The whole payload lives inline in the document node's attrs — no row, no join.
     */
    public const STORAGE_INLINE = 'inline';

    /**
     * The node points at an existing chatom attachment; carries no state of its own.
     */
    public const STORAGE_ATTACHMENT = 'attachment';

    public const STORAGES = [self::STORAGE_CHILD_TABLE, self::STORAGE_INLINE, self::STORAGE_ATTACHMENT];

    /**
     * A self-contained frozen copy of the shared object travels in the node.
     */
    public const POLICY_SNAPSHOT = 'snapshot';

    /**
     * A live pointer to the consumer's own model is kept; render reads through.
     */
    public const POLICY_REFERENCE = 'reference';

    /**
     * Both a frozen snapshot and a live pointer are kept (per-kind hybrid, Q4).
     */
    public const POLICY_BOTH = 'both';

    public const REFERENCE_POLICIES = [self::POLICY_SNAPSHOT, self::POLICY_REFERENCE, self::POLICY_BOTH];

    /**
     * The extension node sits between blocks (its own line).
     */
    public const NODE_BLOCK = 'block';

    /**
     * The extension node sits inline within a paragraph.
     */
    public const NODE_INLINE = 'inline';

    public const NODE_KINDS = [self::NODE_BLOCK, self::NODE_INLINE];

    /**
     * @param  string  $slug  `vendor.kind`, e.g. chatom.image
     * @param  class-string<ExtensionPayload>|null  $payload  payload contract, null for payload-less kinds
     * @param  class-string<ExtensionHandler>|null  $handler  handler contract, null for render-only kinds
     */
    public function __construct(
        public string $slug,
        public int $version = 1,
        public ?string $payload = null,
        public bool $interactive = false,
        public string $storage = self::STORAGE_INLINE,
        public string $referencePolicy = self::POLICY_SNAPSHOT,
        public ?string $handler = null,
        public string $nodeKind = self::NODE_BLOCK,
    ) {
        $this->guard();
    }

    /**
     * Whether this kind hydrates and validates a typed `data` payload. Render-only
     * kinds that point at attachments (chatom.image) carry no payload contract.
     */
    public function hasPayload(): bool
    {
        return $this->payload !== null;
    }

    /**
     * Hydrate a definition from a plain config array (config-cache safe: scalars
     * and class-strings only). The slug is mandatory — it is the registry key —
     * so a config block without it is malformed. Missing optional keys fall back
     * to the constructor defaults.
     *
     * @param  array<string, mixed>  $config
     */
    public static function fromArray(array $config): self
    {
        $slug = $config['slug'] ?? null;

        if (! is_string($slug) || $slug === '') {
            throw new InvalidExtensionDefinitionException('An extension definition requires a non-empty string "slug".');
        }

        /** @var class-string<ExtensionPayload>|null $payload */
        $payload = self::nullableClassString(value: $config['payload'] ?? null);

        /** @var class-string<ExtensionHandler>|null $handler */
        $handler = self::nullableClassString(value: $config['handler'] ?? null);

        return new self(
            slug: $slug,
            version: (int) ($config['version'] ?? 1),
            payload: $payload,
            interactive: (bool) ($config['interactive'] ?? false),
            storage: (string) ($config['storage'] ?? self::STORAGE_INLINE),
            referencePolicy: (string) ($config['reference_policy'] ?? self::POLICY_SNAPSHOT),
            handler: $handler,
            nodeKind: (string) ($config['node_kind'] ?? self::NODE_BLOCK),
        );
    }

    /**
     * Immutable copy with the provided fields overridden — the layering primitive
     * used by ExtensionRegistry::fromConfig when config tweaks a preset.
     *
     * @param  class-string<ExtensionPayload>|null  $payload
     * @param  class-string<ExtensionHandler>|null  $handler
     */
    public function with(
        ?string $slug = null,
        ?int $version = null,
        ?string $payload = null,
        ?bool $interactive = null,
        ?string $storage = null,
        ?string $referencePolicy = null,
        ?string $handler = null,
        ?string $nodeKind = null,
    ): self {
        return new self(
            slug: $slug ?? $this->slug,
            version: $version ?? $this->version,
            payload: $payload ?? $this->payload,
            interactive: $interactive ?? $this->interactive,
            storage: $storage ?? $this->storage,
            referencePolicy: $referencePolicy ?? $this->referencePolicy,
            handler: $handler ?? $this->handler,
            nodeKind: $nodeKind ?? $this->nodeKind,
        );
    }

    /**
     * Validate the slug format and the enum-ish fields at construction so a
     * malformed definition can never enter the registry.
     */
    private function guard(): void
    {
        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*\.[a-z0-9]+(?:-[a-z0-9]+)*$/', $this->slug) !== 1) {
            throw new InvalidExtensionDefinitionException(
                "An extension slug must be `vendor.kind` (lowercase, dot-separated); got [{$this->slug}].",
            );
        }

        $this->guardEnum(value: $this->storage, allowed: self::STORAGES, field: 'storage');
        $this->guardEnum(value: $this->referencePolicy, allowed: self::REFERENCE_POLICIES, field: 'referencePolicy');
        $this->guardEnum(value: $this->nodeKind, allowed: self::NODE_KINDS, field: 'nodeKind');

        if ($this->interactive && $this->handler === null) {
            throw new InvalidExtensionDefinitionException(
                "An interactive extension [{$this->slug}] requires a handler class-string.",
            );
        }
    }

    /**
     * @param  array<int, string>  $allowed
     */
    private function guardEnum(string $value, array $allowed, string $field): void
    {
        if (! in_array($value, $allowed, strict: true)) {
            $list = implode(', ', $allowed);

            throw new InvalidExtensionDefinitionException(
                "An extension [{$this->slug}] {$field} must be one of: {$list}; got [{$value}].",
            );
        }
    }

    /**
     * Coerce a config value to a non-empty class-string or null. A non-string or
     * empty value collapses to null (a payload-less / render-only definition).
     *
     * @return class-string|null
     */
    private static function nullableClassString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
