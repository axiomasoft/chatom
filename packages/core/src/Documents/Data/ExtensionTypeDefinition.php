<?php

declare(strict_types=1);

namespace Chatom\Documents\Data;

use Chatom\Attributes\Spi;
use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Documents\Contracts\ExtensionHandler;
use Chatom\Documents\Contracts\MessageNodePayload;
use Chatom\Documents\Exceptions\InvalidExtensionDefinitionException;
use Illuminate\Database\Eloquent\Model;

/**
 * Behaviour-and-policy value object for one extension-node (ADR, Part A1),
 * mirroring ChannelTypeDefinition: a `final readonly` VO holding only cheap,
 * synchronous, app-global facts about a node type — its slug, version, payload
 * contract, where its state is stored, how a shared source is referenced, and
 * (interactive kinds) the handler that owns its action round-trip.
 *
 * Like ChannelTypeDefinition it is config-cache safe: every field is a scalar or
 * a class-string, hydrated through fromArray() from the `nodes` config block.
 * The slug format (`vendor.kind`) and the enum-ish fields are guarded at
 * construction so a malformed definition fails fast at boot.
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
final readonly class ExtensionTypeDefinition
{
    /**
     * State lives in a per-kind typed child table (Slice 4) keyed by instanceId.
     */
    public const string STORAGE_CHILD_TABLE = 'child_table';

    /**
     * The whole payload lives inline in the document node's attrs — no row, no join.
     */
    public const string STORAGE_INLINE = 'inline';

    /**
     * The node points at an existing chatom attachment; carries no state of its own.
     */
    public const string STORAGE_ATTACHMENT = 'attachment';

    public const array STORAGES = [self::STORAGE_CHILD_TABLE, self::STORAGE_INLINE, self::STORAGE_ATTACHMENT];

    /**
     * A self-contained frozen copy of the shared object travels in the node.
     */
    public const string POLICY_SNAPSHOT = 'snapshot';

    /**
     * A live pointer to the consumer's own model is kept; render reads through.
     */
    public const string POLICY_REFERENCE = 'reference';

    /**
     * Both a frozen snapshot and a live pointer are kept (per-kind hybrid, Q4).
     */
    public const string POLICY_BOTH = 'both';

    public const array REFERENCE_POLICIES = [self::POLICY_SNAPSHOT, self::POLICY_REFERENCE, self::POLICY_BOTH];

    /**
     * The extension node sits between blocks (its own line).
     */
    public const string NODE_BLOCK = 'block';

    /**
     * The extension node sits inline within a paragraph.
     */
    public const string NODE_INLINE = 'inline';

    public const array NODE_KINDS = [self::NODE_BLOCK, self::NODE_INLINE];

    /**
     * @param  string  $slug  `vendor.kind`, e.g. chatom.image
     * @param  class-string<MessageNodePayload>|null  $payload  payload contract, null for payload-less kinds
     * @param  class-string<ExtensionHandler>|null  $handler  handler contract, null for render-only kinds
     * @param  class-string|null  $model  the typed child Eloquent model for a
     *                                    storage:child_table kind (Slice 4) — the row
     *                                    PersistExtensionNodeState writes keyed by instanceId
     *                                    and the read surface merges state back from;
     *                                    null (and forbidden) for inline/attachment kinds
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
        public ?string $model = null,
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
     * Whether this kind persists its instance state in a per-kind typed child
     * table (Slice 4), keyed by the node's instanceId. inline/attachment kinds
     * ride entirely in the document node attrs and write no row.
     */
    public function usesChildTable(): bool
    {
        return $this->storage === self::STORAGE_CHILD_TABLE;
    }

    /**
     * Hydrate a definition from a plain config array (config-cache safe: scalars
     * and class-strings only). The slug is mandatory — it is the registry key —
     * so a config block without it is malformed. Missing optional keys fall back
     * to the constructor defaults.
     */
    public static function fromReader(ConfigReader $config, string $defaultSlug = ''): self
    {
        $slug = $config->string('slug', $defaultSlug, pattern: '/^[a-z0-9]+(?:-[a-z0-9]+)*\.[a-z0-9]+(?:-[a-z0-9]+)*$/');
        $version = $config->int('version', 1, 1, PHP_INT_MAX);
        $payload = $config->nullableClassName('payload', null, MessageNodePayload::class);
        $interactive = $config->bool('interactive', false);
        $storage = $config->oneOf('storage', self::STORAGE_INLINE, self::STORAGES);
        $referencePolicy = $config->oneOf('reference_policy', self::POLICY_SNAPSHOT, self::REFERENCE_POLICIES);
        $handler = $config->nullableClassName('handler', null, ExtensionHandler::class);
        $nodeKind = $config->oneOf('node_kind', self::NODE_BLOCK, self::NODE_KINDS);
        $model = $config->nullableClassName('model', null, Model::class);

        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*\.[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) !== 1) {
            $config->fail('slug', 'requires a non-empty vendor.kind slug');
            $slug = 'invalid.definition';
        }

        if ($interactive && $handler === null) {
            $config->fail('handler', 'an interactive extension requires a handler class-string');
            $interactive = false;
        }

        if ($storage === self::STORAGE_CHILD_TABLE && $model === null) {
            $config->fail('model', 'a child_table extension requires a child model class-string');
            $storage = self::STORAGE_INLINE;
        }

        if ($storage !== self::STORAGE_CHILD_TABLE && $model !== null) {
            $config->fail('model', 'a rowless extension must not declare a child model');
            $model = null;
        }

        return new self($slug, $version, $payload, $interactive, $storage, $referencePolicy, $handler, $nodeKind, $model);
    }

    /**
     * Immutable copy with the provided fields overridden — the layering primitive
     * used by ExtensionRegistry::fromConfig when config tweaks a preset.
     *
     * @param  class-string<MessageNodePayload>|null  $payload
     * @param  class-string<ExtensionHandler>|null  $handler
     * @param  class-string|null  $model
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
        ?string $model = null,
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
            model: $model ?? $this->model,
        );
    }

    /**
     * Validate the slug format and the enum-ish fields at construction so a
     * malformed definition can never enter the registry.
     */
    private function guard(): void
    {
        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*\.[a-z0-9]+(?:-[a-z0-9]+)*$/', $this->slug) !== 1) {
            throw InvalidExtensionDefinitionException::forMessage(
                "An extension slug must be `vendor.kind` (lowercase, dot-separated); got [{$this->slug}].",
            );
        }

        $this->guardEnum(value: $this->storage, allowed: self::STORAGES, field: 'storage');
        $this->guardEnum(value: $this->referencePolicy, allowed: self::REFERENCE_POLICIES, field: 'referencePolicy');
        $this->guardEnum(value: $this->nodeKind, allowed: self::NODE_KINDS, field: 'nodeKind');

        if ($this->interactive && $this->handler === null) {
            throw InvalidExtensionDefinitionException::forMessage(
                "An interactive extension [{$this->slug}] requires a handler class-string.",
            );
        }

        $this->guardContracts();
        $this->guardChildModel();
    }

    /**
     * Verify the declared class-strings exist and implement the right contract
     * (Slice 3 carry-forward, review finding #4): a payload must be an
     * MessageNodePayload, a handler an ExtensionHandler, a child model an Eloquent
     * Model. A class that does not exist or does not satisfy its contract is a
     * boot-time misconfiguration — fail fast here rather than fataling deep in the
     * write/read/action path when the class is finally instantiated.
     */
    private function guardContracts(): void
    {
        $this->guardContract(class: $this->payload, contract: MessageNodePayload::class, role: 'payload');
        $this->guardContract(class: $this->handler, contract: ExtensionHandler::class, role: 'handler');
        $this->guardContract(class: $this->model, contract: Model::class, role: 'model');
    }

    /**
     * Guard a single optional class-string against a contract. A null reference is
     * legitimate (a payload-less / render-only / inline kind); a non-null one must
     * name an existing class that is-a the contract.
     */
    private function guardContract(?string $class, string $contract, string $role): void
    {
        if ($class === null) {
            return;
        }

        if (! class_exists($class)) {
            throw InvalidExtensionDefinitionException::forMessage(
                "The {$role} class [{$class}] declared by extension [{$this->slug}] does not exist.",
            );
        }

        if (! is_a($class, $contract, allow_string: true)) {
            throw InvalidExtensionDefinitionException::forMessage(
                "The {$role} class [{$class}] declared by extension [{$this->slug}] must implement {$contract}.",
            );
        }
    }

    /**
     * Tie the child-model reference to the storage tier (Slice 4): a
     * storage:child_table kind MUST name the typed child Eloquent model
     * PersistExtensionNodeState writes its instance row through, while an inline/attachment
     * kind (whose whole payload rides in the document node) must NOT — a model on
     * a rowless kind is a misconfiguration that would silently never be used.
     */
    private function guardChildModel(): void
    {
        if ($this->storage === self::STORAGE_CHILD_TABLE && $this->model === null) {
            throw InvalidExtensionDefinitionException::forMessage(
                "A storage:child_table extension [{$this->slug}] requires a child model class-string.",
            );
        }

        if ($this->storage !== self::STORAGE_CHILD_TABLE && $this->model !== null) {
            throw InvalidExtensionDefinitionException::forMessage(
                "A storage:{$this->storage} extension [{$this->slug}] must not declare a child model "
                .'(its state rides inline in the document node).',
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

            throw InvalidExtensionDefinitionException::forMessage(
                "An extension [{$this->slug}] {$field} must be one of: {$list}; got [{$value}].",
            );
        }
    }
}
