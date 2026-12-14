---
title: Documents and nodes
description: How a chatom message body is stored as a structured document, how plugins add node types, and how node data is versioned and upgraded.
---

# Documents and nodes

<!-- source: packages/core/src/Documents/Data/MessageDocument.php, packages/core/src/Documents/NodeDefinition.php, packages/core/src/Documents/Internal/Services/DocumentValidator.php, packages/core/src/Documents/Internal/Services/NodeVersioning.php, packages/core/src/Documents/Internal/Console/UpgradeNodesCommand.php -->

A message body is not a string. It is a **document**: a ProseMirror/TipTap-compatible JSON tree that is the one canonical content of a message. The plain-text `body` you see next to it is a projection derived from the document for search, notifications and fallbacks.

## The document shape

```json
{
  "schemaVersion": 1,
  "type": "doc",
  "content": [
    { "type": "paragraph", "content": [{ "type": "text", "text": "Hello team" }] }
  ]
}
```

`Chatom\Documents\Data\MessageDocument` wraps the decoded tree. `MessageDocument::fromPlainText()` builds a single-paragraph document, `MessageDocument::fromArray()` hydrates a decoded one. Reading is lossless: node types a reader does not know are kept as they are.

Only the write boundary is strict. Before a message is stored, the document validator accepts:

| Level | Allowed node types |
| --- | --- |
| Block | `paragraph`, `extension` |
| Inline | `text`, `mention`, `link`, `emoji`, `extension` |

Text marks are limited to `bold`, `italic` and `code`; links are limited to the `http`, `https` and `mailto` protocols. The size of a document is bounded by the `chatom.messages` limits (`max_nodes`, `max_content_bytes`, `max_depth`, `max_length`) — see the [config schema](/reference/config-schema). A document that breaks a rule rejects the whole send.

## Extension nodes

Everything beyond text, mentions, links and emoji is an **extension node**: a node of type `extension` whose `attrs` name a registered kind.

```json
{
  "type": "extension",
  "attrs": {
    "ext": "acme.badge",
    "instanceId": "b1",
    "version": 1,
    "fallbackText": "New",
    "data": { "label": "New" }
  }
}
```

| Attribute | Meaning |
| --- | --- |
| `ext` | The node slug, `vendor.kind`. |
| `instanceId` | Identifies this node inside its message. Letters, digits, `.`, `_` and `-`, at most 128 characters. |
| `version` | The version of the node's `data` shape the node was written with. |
| `fallbackText` | Required, non-empty. The text shown where the node cannot be rendered, and the node's part of the plain-text projection. |
| `data` | The payload. A plugin validates it at the write boundary. |
| `source` | Optional object `{ type, id }` that points at the consumer's source object (see `reference` below). `type` is a morph alias of the model (`^[a-z][a-z0-9_.:-]{0,63}$`), never a class name: a node whose reference policy stores the pointer and carries another `type` is refused with `validation_failed`. |

A [plugin](/advanced/plugins) contributes a kind with `PluginRegistrar::node()` and a `Chatom\Documents\NodeDefinition`. The definition holds scalars, enums and class names only, so it survives the definitions cache:

```php class=illustrative
use Chatom\Documents\NodeDefinition;

NodeDefinition::make('acme.badge')
    ->version(2)
    ->codec(BadgeCodec::class)
    ->upgraders(BadgeV1ToV2::class);
```

| Part | Role |
| --- | --- |
| `codec` | A `Chatom\Documents\Contracts\NodeCodec` that decodes the node `data` into a typed `MessageNodePayload` and encodes it back. A node without a codec carries no typed payload. |
| `upgraders` | One `Chatom\Documents\Contracts\NodeUpgrader` per past version, in order. |
| `kind` | `NodeKind::Block` (its own line) or `NodeKind::Inline` (inside a paragraph). |
| `storage` | `NodeStorage::Inline` keeps the whole payload in the node. `ChildState` keeps state in a typed child table keyed by `instanceId`. `External` points at data stored elsewhere. |
| `reference` | `ReferencePolicy::Snapshot` freezes a copy of the source object into the node, `Reference` keeps a live pointer, `Both` keeps both. |
| `interactive` | Names an `ExtensionHandlerV2` that owns the node's actions, such as a poll vote. |

A pointer stored before this rule may still hold a class name. It keeps working as stored, an edit that carries it unchanged is accepted, and `chatom:doctor` lists such rows (`DOC-STORED-001`); chatom never rewrites them.

The `chatom:make-extension` command scaffolds a node. The [plugin guide](/advanced/plugins) walks through a complete one.

## Versions and upgrades

Stored node data is versioned. A definition's `version` is the current one; each upgrader moves the data one version forward (v1→v2, v2→v3, and so on). The same chain runs everywhere, so upgraders must be pure and deterministic.

| Stored version | What readers do |
| --- | --- |
| Older than the definition | Upgrade lazily through the chain when the node is read or edited. |
| Equal to the definition | Decode as is. |
| Newer than the definition, or below 1 | Treat the node as opaque (`unknown`). It is shown as unknown and never rewritten. |

## Unknown nodes

A node whose slug is not registered, or belongs to a plugin that is disabled, is not an error when it is read. It stays in the stored document untouched and is reported as `unknown`, so disabling a plugin or reading with an older server never destroys content. A send that carries a node of an unregistered kind is rejected, and an edit may only keep such a stored node byte-for-byte unchanged. A node written with a version newer than the definition, or an older one on a new send, is rejected too; only an edit may carry an older version, and it is validated again after the upgrade chain has run.

## Upgrading stored data eagerly

Lazy upgrades leave old data in storage until someone reads it. To rewrite it now:

```sh
php artisan chatom:nodes:upgrade --dry-run
php artisan chatom:nodes:upgrade --node=acme.badge --chunk=500
```

Each message is rewritten with one update guarded by its revision, so a concurrent edit wins and is counted as a conflict. If a node cannot be upgraded or decoded, its message stays untouched and the command exits with status 1. See the [commands reference](/reference/artisan-commands#chatom-nodes-upgrade).

## Related

- [Operations and idempotency](/concepts/operations-and-idempotency) — how a send that carries a document passes the pipeline.
- [Per-viewer projection](/concepts/per-viewer-projection) — how interactive nodes get viewer-specific state.
- [Writing a plugin](/advanced/plugins)

## Owner-only references

A codec may additionally implement `Chatom\Documents\Contracts\ProjectsPublicNode`. Its pure `publicAttributes()`
returns the extension attributes safe for every recipient. Shared content, `nodes`, derived body, realtime capture and
push preview use this projection; trusted snapshots and canonical storage remain lossless. `NodeCodec` and existing
Implement interfaces have no new required methods. A codec without this capability keeps its existing behavior.

For references that must remain private after plugin disable/removal, persist `attrs.disclosure: "owner"`. Without a
registered projector, core emits an empty data object and the fixed `[Reference]` fallback, preserving identity/version
on the public surface. The marker is opt-in; ordinary unknown nodes remain unchanged. An owner projector must also
redact future and invalid stored versions. Never grant disclosure using client attrs. Per-viewer refs use the existing
`ProvidesViewerProjection` seam and the source owner's current display authorization, separately from message access.

Pipeline stages can inspect send/edit content, original stored edit content and extra metadata through the optional
read-only `MessageContentData` capability, including the caller-supplied send receipt key (null for edits).
This permits a consumer to reserve an owner-only client-key namespace and protect trusted node identities on edits without
importing core Internal or changing `MessagePipeData` implementers. The optional consumer integration is
[`integrations/agentools-chatom`](https://github.com/axiomasoft/chatom/blob/main/integrations/agentools-chatom/README.md), which documents its qualification boundaries.
