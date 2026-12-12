<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Services;

use Chatom\Actors\Data\ActorRef;
use Chatom\Configuration\Internal\Settings\MessageLimits;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Exceptions\NodePayloadException;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\NodeDefinition;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\ContentRejection;
use Chatom\Support\Internal\CanonicalJson;
use Chatom\Support\Internal\Values;
use Illuminate\Support\Facades\Validator;
use Packman\Attributes\Internal;
use Throwable;

/**
 * The write-boundary gate for a chatom message document (security canon).
 * It walks the node tree and rejects anything outside the v1 allowlist with a
 * precise per-field reason — node types, marks, link protocols and the shape of
 * an extension node. Validation is strict: a client may only SEND a document
 * built from the registered node set (unknown nodes are preserved by
 * MessageDocument but never accepted on write).
 *
 * Validation is TOTAL: every node reached anywhere in the tree passes through
 * type + attrs + children validation — there is no branch that stops descending
 * while children remain. Leaf/atom inline nodes (text, mention, emoji, the
 * inline extension) may NOT carry a `content` array; `link` is the one inline
 * node that may contain inline children, and each child is recursed into and
 * validated as an inline node. So a `javascript:` link or an unknown node nested
 * under any inline node is rejected, never persisted verbatim.
 *
 * The walk also counts every visited node and tracks nesting depth, rejecting
 * once the configured node ceiling OR the depth ceiling is crossed (DoS guard +
 * a client-parity cap), both folded into this single traversal rather than a
 * separate O(N) pass.
 *
 * Extension nodes are gated against the NodeRegistry (the slug allowlist):
 * a doc may only carry a REGISTERED extension slug at its current version, and
 * when the definition declares a codec the node's `data` is decoded and run
 * through the payload's rules(). The registry is optional — constructed without
 * one (a minimal/unit context) the validator degrades to the shape-only check;
 * in the app it is always injected.
 *
 * Send and edit differ only in how stored nodes are treated: a send must
 * carry current versions of registered nodes; an edit upgrades outdated nodes
 * through their upgrade chain and may carry an unknown node only unchanged.
 */
#[Internal]
final class DocumentValidator
{
    /**
     * Block-level node types permitted at the document root and as block
     * children. `extension` is block-or-inline, validated by shape (see below).
     */
    private const array BLOCK_NODES = ['paragraph', 'extension'];

    /**
     * Inline node types permitted inside a block's content array.
     */
    private const array INLINE_NODES = ['text', 'mention', 'link', 'emoji', 'extension'];

    /**
     * Inline marks permitted on a `text` node.
     */
    private const array ALLOWED_MARKS = ['bold', 'italic', 'code'];

    /**
     * URL schemes a `link` node may target. Anything else (javascript:, data:,
     * file:, …) is rejected at the write boundary — never rendered.
     */
    private const array ALLOWED_LINK_PROTOCOLS = ['http', 'https', 'mailto'];

    /**
     * Upper bound for an extension node's `instanceId`, kept well under the
     * instance_id VARCHAR(255) column so an over-long id is turned away at the
     * write boundary (invisible on SQLite, a hard error on MySQL/Postgres) rather
     * than truncated, and the updateOrCreate(space, message_id, instance_id) key
     * surface stays tight.
     */
    private const int MAX_INSTANCE_ID_LENGTH = 128;

    /**
     * Charset an extension node's `instanceId` may use — an opaque slug-like token
     * (alphanumerics plus dot, underscore, hyphen). Anything else is rejected, so
     * the id is safe as a composite-key segment and a stable resolver lookup.
     */
    private const string INSTANCE_ID_PATTERN = '/^[A-Za-z0-9._-]+$/D';

    /**
     * Running count of nodes visited in the current validation walk, checked
     * against the configured ceiling on each visit (DoS guard). Reset at
     * the start of every validate() call so the validator stays reusable.
     */
    private int $nodeCount = 0;

    /**
     * The `instanceId` of every extension node seen so far in the current walk,
     * used as a set to reject a document carrying two extension nodes that share
     * one instanceId. A collision would silently collapse on write
     * (PersistExtensionNodeState' updateOrCreate is last-write-win on
     * (space, message_id, instance_id)) and desync the resolved read surface, so
     * it is turned away at the write boundary. Reset per validate() call.
     *
     * @var array<string, true>
     */
    private array $seenInstanceIds = [];

    /**
     * Whether the current walk validates an edit, and the extension nodes of the
     * stored document by instanceId (the only unknown nodes an edit may carry).
     *
     * @var array<string, array<string, mixed>>
     */
    private array $storedNodes = [];

    private bool $editing = false;

    /**
     * The extension-node allowlist + payload-rule source. Optional: a null or
     * empty registry means "no registry context" and the extension check falls
     * back to the shape-only seam (instanceId/version/fallbackText present).
     */
    public function __construct(
        private readonly MessageLimits $limits,
        private readonly ?NodeRegistry $nodes = null,
    ) {}

    /**
     * Validate the whole document, throwing MessageRejectedException on the first
     * violation. A valid document passes silently. The walk also counts every
     * visited node and rejects past the configured node ceiling (folded into this
     * single traversal — no extra pass).
     */
    public function validate(MessageDocument $document): void
    {
        $this->walk(document: $document, editing: false, stored: null);
    }

    /**
     * Validate an edited document: outdated registered nodes are upgraded through their upgrade chain, and the
     * returned document is the one to persist (the same instance when nothing was upgraded). An unknown node is
     * accepted only when the stored document carried it with the same instanceId and identical attrs.
     *
     * @throws MessageRejectedException
     */
    public function validateEdit(MessageDocument $document, ?MessageDocument $stored = null): MessageDocument
    {
        $this->walk(document: $document, editing: true, stored: $stored);

        if (! $this->nodes instanceof NodeRegistry || $this->nodes->isEmpty()) {
            return $document;
        }
        // Only a document that passed the byte, node and depth bounds is walked again to upgrade it.
        [$upgraded, $failed, $nodes] = new NodeVersioning($this->nodes)->upgradeDocument($document);

        if ($failed !== []) {
            $this->reject(
                detail: "extension_payload_invalid:{$failed[0]}:upgrade_failed",
                message: "Extension [{$failed[0]}] could not be upgraded to its current version.",
            );
        }

        if ($upgraded !== $document) {
            $this->enforceByteBound(document: $upgraded);

            foreach ($nodes as $attrs) {
                $slug = Values::string($attrs['ext']);
                $this->validatePayload(definition: $this->nodes->get($slug), slug: $slug, attrs: Values::record($attrs));
            }
        }

        return $upgraded;
    }

    private function walk(MessageDocument $document, bool $editing, ?MessageDocument $stored): void
    {
        $this->nodeCount = 0;
        $this->seenInstanceIds = [];
        $this->editing = $editing;
        $this->storedNodes = [];

        try {
            foreach ($stored?->extensionNodes() ?? [] as $attrs) {
                if (is_string($attrs['instanceId'] ?? null)) {
                    $this->storedNodes[$attrs['instanceId']] = $attrs;
                }
            }

            $this->enforceByteBound(document: $document);

            if ($document->schemaVersion > MessageDocument::SCHEMA_VERSION) {
                $this->reject(
                    detail: 'unsupported_schema_version',
                    message: "Unsupported chatom document schemaVersion [{$document->schemaVersion}].",
                );
            }

            foreach ($document->content as $node) {
                $this->validateBlockNode(node: $node, depth: 1);
            }
        } finally {
            $this->nodeCount = 0;
            $this->seenInstanceIds = [];
            $this->editing = false;
            $this->storedNodes = [];
        }
    }

    /**
     * Reject a document whose serialized (JSON-encoded) size exceeds the
     * configured byte ceiling, BEFORE the deep walk runs — so a maliciously huge
     * body is turned away without paying the traversal cost (DoS guard).
     * Only the explicit unsafe switch disables the bound.
     */
    public function enforceByteBound(MessageDocument $document): void
    {
        $max = $this->limits->maxContentBytes;

        if ($this->limits->unbounded) {
            return;
        }

        $encoded = json_encode($document->toArray());

        if ($encoded === false || strlen($encoded) > $max) {
            $this->reject(
                detail: 'content_too_large',
                message: "A chatom document may not exceed {$max} bytes when serialized.",
            );
        }
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function validateBlockNode(array $node, int $depth): void
    {
        $this->countNode();
        $this->enforceDepthBound(depth: $depth);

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
            $this->validateInlineNode(node: $child, depth: $depth + 1);
        }
    }

    /**
     * Validate an inline node and, crucially, RECURSE into any children so no
     * node carries unvalidated descendants. `link` is the only inline node that
     * may hold inline children; every leaf/atom node (text, mention, emoji, the
     * inline extension) is rejected if it carries a `content` array.
     *
     * @param  array<string, mixed>  $node
     */
    private function validateInlineNode(array $node, int $depth): void
    {
        $this->countNode();
        $this->enforceDepthBound(depth: $depth);

        $type = $this->nodeType(node: $node);

        if (! in_array($type, self::INLINE_NODES, strict: true)) {
            $this->reject(detail: "inline_node_not_allowed:{$type}", message: "Inline node [{$type}] is not allowed.");
        }

        match ($type) {
            'text' => $this->validateTextNode(node: $node),
            'mention' => $this->validateMentionNode(node: $node),
            'link' => $this->validateLinkNode(node: $node, depth: $depth),
            'emoji' => $this->validateEmojiNode(node: $node),
            default => $this->validateExtensionNode(node: $node),
        };
    }

    /**
     * Reject any leaf/atom inline node (text, mention, emoji) that carries a
     * `content` array — these node kinds have no inline children, so an array
     * there is a smuggling vector for a forbidden/unknown nested node. Closing it
     * keeps validation total: no node may carry unvalidated children.
     *
     * @param  array<string, mixed>  $node
     */
    private function rejectInlineChildren(array $node, string $type): void
    {
        if (array_key_exists('content', $node)) {
            $this->reject(
                detail: "content_not_allowed:{$type}",
                message: "An inline [{$type}] node may not carry a content array.",
            );
        }
    }

    /**
     * Increment the node counter and reject once the configured ceiling is
     * crossed. Called on every node the walk reaches, so the bound is enforced
     * mid-traversal without a separate counting pass.
     */
    private function countNode(): void
    {
        $this->nodeCount++;

        $max = $this->limits->maxNodes;

        if (! $this->limits->unbounded && $this->nodeCount > $max) {
            $this->reject(
                detail: 'too_many_nodes',
                message: "A chatom document may contain at most {$max} nodes.",
            );
        }
    }

    /**
     * Reject once the walk descends past the configured nesting-depth ceiling.
     * Called on every node the walk reaches with its 1-based depth, so the bound
     * is enforced mid-traversal — mirroring the frontend cap so a deeply-nested
     * but byte-small doc can't pass the server yet break the client. The explicit
     * unsafe switch is the only way to disable this bound.
     */
    private function enforceDepthBound(int $depth): void
    {
        $max = $this->limits->maxDepth;

        if (! $this->limits->unbounded && $depth > $max) {
            $this->reject(
                detail: 'max_depth_exceeded',
                message: "A chatom document may not nest deeper than {$max} levels.",
            );
        }
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function validateTextNode(array $node): void
    {
        $this->rejectInlineChildren(node: $node, type: 'text');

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
        $this->rejectInlineChildren(node: $node, type: 'mention');

        $attrs = $this->attrs(node: $node);

        if (! MentionTarget::names($attrs)) {
            $this->reject(
                detail: 'mention_missing_actor_id',
                message: 'A mention node requires attrs.actorType and attrs.actorId.',
            );
        }

        if (! MentionTarget::of($attrs) instanceof ActorRef) {
            $this->reject(
                detail: 'mention_invalid_target',
                message: 'A mention node needs an attrs.actorId of 1..64 bytes with a lowercase attrs.actorType.',
            );
        }
    }

    /**
     * A `link` is the one inline node that may hold inline children. After its own
     * href/protocol check it recurses into every child and validates it as an
     * inline node — so a `javascript:` link or an unknown node nested under a link
     * is rejected, not persisted verbatim.
     *
     * @param  array<string, mixed>  $node
     */
    private function validateLinkNode(array $node, int $depth): void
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

        foreach ($this->childNodes(node: $node) as $child) {
            $this->validateInlineNode(node: $child, depth: $depth + 1);
        }
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function validateEmojiNode(array $node): void
    {
        $this->rejectInlineChildren(node: $node, type: 'emoji');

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
     * Validate an `extension` node: first its SHAPE (it is an atom — no `content`
     * array — and carries ext/instanceId/version/fallbackText), then its REGISTRY
     * standing. When a registry is present the slug MUST be registered
     * (extension_not_registered otherwise), and when the registered definition
     * declares a payload contract the node's `data` is hydrated and run through
     * the payload's rules() (extension_payload_invalid on the first failure).
     *
     * When no registry is present (a minimal/unit context) the node is accepted
     * as before — shape-only, slug-opaque — so the validator stays usable without
     * container wiring; in the app the singleton is always injected.
     *
     * @param  array<string, mixed>  $node
     */
    private function validateExtensionNode(array $node): void
    {
        $this->rejectInlineChildren(node: $node, type: 'extension');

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

        if (strlen($instanceId) > self::MAX_INSTANCE_ID_LENGTH || preg_match(self::INSTANCE_ID_PATTERN, $instanceId) !== 1) {
            $this->reject(
                detail: 'extension_invalid_instance_id',
                message: 'An extension node attrs.instanceId must be at most 128 chars of [A-Za-z0-9._-].',
            );
        }

        $this->rejectDuplicateInstanceId(instanceId: $instanceId);

        $version = $attrs['version'] ?? null;

        if (! is_int($version)) {
            $this->reject(detail: 'extension_missing_version', message: 'An extension node requires an integer attrs.version.');
        }

        if (array_key_exists('data', $attrs) && ! $this->isJsonObject($attrs['data'])) {
            $this->reject(detail: 'extension_invalid_data', message: 'An extension node attrs.data must be an object.');
        }

        $fallbackText = $attrs['fallbackText'] ?? null;

        if (! is_string($fallbackText) || $fallbackText === '') {
            $this->reject(
                detail: 'extension_missing_fallback_text',
                message: 'An extension node requires a non-empty attrs.fallbackText.',
            );
        }

        if (array_key_exists('source', $attrs) && ! $this->isJsonObject($attrs['source'])) {
            $this->reject(detail: 'extension_invalid_source', message: 'An extension node attrs.source must be an object.');
        }

        $this->validateAgainstRegistry(slug: $ext, attrs: Values::record($attrs));
    }

    /**
     * Reject a document carrying two extension nodes that share one instanceId. The set is built incrementally as the existing walk reaches each
     * extension node — at any depth, nested under a link or paragraph, since this
     * runs from validateExtensionNode which both the block and inline paths call —
     * so no separate full pass is needed. A collision would silently collapse on
     * write (PersistExtensionNodeState' updateOrCreate is last-write-win on
     * (space, message_id, instance_id)) and emit two ResolvedExtension entries
     * carrying the same merged state on read — a real desync — so it is turned
     * away here at the write boundary, before persist.
     */
    private function rejectDuplicateInstanceId(string $instanceId): void
    {
        if (isset($this->seenInstanceIds[$instanceId])) {
            $this->reject(
                detail: 'extension_duplicate_instance_id',
                message: "Two extension nodes share instanceId [{$instanceId}] in one document.",
            );
        }

        $this->seenInstanceIds[$instanceId] = true;
    }

    /**
     * Gate an extension node against the registry. An unregistered slug is rejected on send and accepted on
     * edit only unchanged; a registered node must carry the current version on send (an edit accepts an older one, to
     * be upgraded), never a newer one. When the definition declares a payload the node's `data` is decoded and
     * validated. A null/empty registry means no registry context — accept as before (shape-only, slug-opaque).
     *
     * @param  array<string, mixed>  $attrs
     */
    private function validateAgainstRegistry(string $slug, array $attrs): void
    {
        if (! $this->nodes instanceof NodeRegistry || $this->nodes->isEmpty()) {
            return;
        }

        if (! $this->nodes->has($slug)) {
            $this->validateUnknown(slug: $slug, attrs: Values::record($attrs));

            return;
        }

        // has() proved the slug is registered, so get() cannot throw here.
        $definition = $this->nodes->get($slug);
        $version = Values::integer($attrs['version']);

        if ($version < 1 || $version > $definition->version) {
            $this->reject(
                detail: "extension_version_unsupported:{$slug}:{$version}",
                message: "Extension [{$slug}] version {$version} is not supported; the current version is {$definition->version}.",
            );
        }

        if ($version < $definition->version) {
            if (! $this->editing) {
                $this->reject(
                    detail: "extension_version_outdated:{$slug}:{$version}",
                    message: "Extension [{$slug}] version {$version} is outdated; send version {$definition->version}.",
                );
            }

            // Validated against the current version once the upgrade chain has run (validateEdit()).
            return;
        }

        if (! $this->nodes->hasPayload($definition)) {
            return;
        }

        $this->validatePayload(definition: $definition, slug: $slug, attrs: Values::record($attrs));
    }

    /**
     * An unknown (unregistered or disabled) node is opaque: a send is rejected; an edit may only carry it back exactly
     * as stored — same instanceId, identical attrs (key order aside, jsonb does not keep it).
     *
     * @param  array<string, mixed>  $attrs
     */
    private function validateUnknown(string $slug, array $attrs): void
    {
        if (! $this->editing) {
            $this->reject(
                detail: "extension_not_registered:{$slug}",
                message: "Extension [{$slug}] is not registered.",
            );
        }
        $stored = $this->storedNodes[Values::string($attrs['instanceId'])] ?? null;

        if ($stored === null || CanonicalJson::of($stored) !== CanonicalJson::of($attrs)) {
            $this->reject(
                detail: "extension_unknown_modified:{$slug}",
                message: "Extension [{$slug}] is not registered; an edit may only keep its stored node unchanged.",
            );
        }
    }

    /**
     * Decode the node's `data` through the definition's codec and run its rules() with a Laravel validator. Decoding
     * is guarded so a codec that throws on malformed input still surfaces a precise rejection.
     *
     * @param  array<string, mixed>  $attrs
     */
    private function validatePayload(NodeDefinition $definition, string $slug, array $attrs): void
    {
        assert($this->nodes instanceof NodeRegistry);
        /** @var array<string, mixed> $data */
        $data = is_array($attrs['data'] ?? null) ? $attrs['data'] : [];

        try {
            $payload = $this->nodes->decode($definition, $data);
            $rules = $payload?->rules() ?? [];
        } catch (NodePayloadException $exception) {
            $this->reject(
                detail: "extension_payload_invalid:{$slug}:{$exception->reason}",
                message: "Extension [{$slug}] payload is invalid: {$exception->getMessage()}",
            );
        } catch (Throwable $exception) {
            $this->reject(
                detail: "extension_payload_invalid:{$slug}:hydration_failed",
                message: "Extension [{$slug}] payload could not be hydrated: {$exception->getMessage()}.",
            );
        }

        $validator = Validator::make($data, $rules);

        if ($validator->fails()) {
            $detail = (string) array_key_first($validator->errors()->toArray());

            $this->reject(
                detail: "extension_payload_invalid:{$slug}:{$detail}",
                message: "Extension [{$slug}] payload is invalid: {$validator->errors()->first()}",
            );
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
     * JSON objects decode to associative arrays. An empty array is `{}`. A non-empty list is a JSON array.
     */
    private function isJsonObject(mixed $value): bool
    {
        return is_array($value) && (! array_is_list($value) || $value === []);
    }

    private function reject(string $detail, string $message): never
    {
        throw new MessageRejectedException(reason: new ContentRejection($detail), message: $message);
    }
}
