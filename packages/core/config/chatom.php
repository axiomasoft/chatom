<?php

declare(strict_types=1);
use Chatom\Audit\DatabaseAuditRecorder;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Mentions\Mention;
use Chatom\Models\Messages\Message;
use Chatom\Models\Operations\OperationReceipt;
use Chatom\Models\Pins\Pin;
use Chatom\Models\Reactions\Reaction;
use Chatom\Panels\DefaultChatPanel;
use Chatom\Pipeline\Pipes\ApplyContentFilters;
use Chatom\Pipeline\Pipes\AttachExtensions;
use Chatom\Pipeline\Pipes\AuthorizeSender;
use Chatom\Pipeline\Pipes\BroadcastMessage;
use Chatom\Pipeline\Pipes\EnforceRateLimit;
use Chatom\Pipeline\Pipes\NormalizeContent;
use Chatom\Pipeline\Pipes\NotifyOfflineMembers;
use Chatom\Pipeline\Pipes\ParseMentions;
use Chatom\Pipeline\Pipes\PersistAttachments;
use Chatom\Pipeline\Pipes\PersistMentions;
use Chatom\Pipeline\Pipes\PersistMessage;
use Chatom\Pipeline\Pipes\TriggerWebhooks;
use Chatom\Pipeline\Pipes\ValidateAttachments;
use Chatom\Pipeline\Pipes\ValidateContent;
use Chatom\Schema\AutoIncrementIds;
use Chatom\Schema\UlidIds;
use Chatom\Schema\Uuid7Ids;
use Chatom\Telemetry\NullSignalRecorder;

return [

    /*
    |--------------------------------------------------------------------------
    | HTTP routing
    |--------------------------------------------------------------------------
    */
    'route' => [
        'prefix' => env('CHATOM_ROUTE_PREFIX', 'api/v1/chatom'),
        'middleware' => ['api'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Acting user resolution (headless / HTTP access layer)
    |--------------------------------------------------------------------------
    | chatom never owns authentication. The ResolveChatomUser middleware resolves
    | the acting Chatable through the configured resolver, falling back to the
    | guard's authenticated user (AuthUserResolver). `model` is the Chatable model
    | used to resolve an actor by id; it defaults to the application user model.
    */
    'user' => [
        'resolver' => env('CHATOM_USER_RESOLVER'),
        'model' => env('CHATOM_USER_MODEL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Base (default-panel) table names — shared schema (D12)
    |--------------------------------------------------------------------------
    | Migrations read these in runtime; panels override per-entity via map (D3).
    */
    'table_names' => [
        'channels' => 'chatom_channels',
        'members' => 'chatom_members',
        'messages' => 'chatom_messages',
        'reactions' => 'chatom_reactions',
        'attachments' => 'chatom_attachments',
        'pins' => 'chatom_pins',
        'mentions' => 'chatom_mentions',
        'receipts' => 'chatom_receipts',
        'outbox' => 'chatom_outbox',
        'webhook_endpoints' => 'chatom_webhook_endpoints',
        'webhook_deliveries' => 'chatom_webhook_deliveries',
    ],

    /*
    |--------------------------------------------------------------------------
    | Default-panel Eloquent models — swappable per entity (D3)
    |--------------------------------------------------------------------------
    | Relations resolve the related class through this map, so an application
    | may extend/replace a model without forking the package.
    */
    'models' => [
        'channel' => Channel::class,
        'member' => ChannelMember::class,
        'message' => Message::class,
        'reaction' => Reaction::class,
        'attachment' => 'Chatom\\Attachments\\Models\\Attachment',
        'pin' => Pin::class,
        'mention' => Mention::class,
        'receipt' => OperationReceipt::class,
        'outbox' => 'Chatom\\Models\\Webhooks\\OutboxMessage',
        'webhook_endpoint' => 'Chatom\\Models\\Webhooks\\WebhookEndpoint',
        'webhook_delivery' => 'Chatom\\Models\\Webhooks\\WebhookDelivery',
    ],

    /*
    |--------------------------------------------------------------------------
    | Primary key strategy (default; per-panel override at generation time)
    |--------------------------------------------------------------------------
    | uuid7 (recommended, time-sortable) | ulid | bigint
    */
    'ids' => [
        'default' => env('CHATOM_ID_STRATEGY', 'uuid7'),
        'strategies' => [
            'uuid7' => Uuid7Ids::class,
            'ulid' => UlidIds::class,
            'bigint' => AutoIncrementIds::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Swappable drivers (resolved by ChatManager)
    |--------------------------------------------------------------------------
    */
    'drivers' => [
        'broadcast' => env('CHATOM_BROADCAST', 'null'),     // echo|redis from chatom-delivery, else null
        'storage' => env('CHATOM_STORAGE', 'null'),         // flysystem from chatom-attachments, else null
        'push' => env('CHATOM_PUSH', 'null'),               // null until a push driver is extended
        'search' => env('CHATOM_SEARCH', 'null'),           // database from chatom-search, else null
        'presence' => env('CHATOM_PRESENCE', 'array'),      // cache|redis from chatom-presence, else array
    ],

    /*
    |--------------------------------------------------------------------------
    | Ephemeral presence / typing (PresenceStore TTL, seconds)
    |--------------------------------------------------------------------------
    */
    'presence' => [
        'heartbeat_ttl' => 30,
        'typing_ttl' => 5,
    ],

    /*
    |--------------------------------------------------------------------------
    | Cursor pagination bounds
    |--------------------------------------------------------------------------
    */
    'pagination' => [
        'default_limit' => 50,
        'max_limit' => 100,
    ],

    /*
    |--------------------------------------------------------------------------
    | Panels — list of ChatPanelProvider FQCN (config-cache safe)
    |--------------------------------------------------------------------------
    | Compiled at boot by ConfigurationCompiler into an immutable
    | RuntimeDefinitions snapshot. Closures are forbidden here: they cannot
    | survive `php artisan config:cache`.
    */
    'panels' => [],

    'default_panel' => DefaultChatPanel::class,

    /*
    |--------------------------------------------------------------------------
    | Generated per-panel migrations
    |--------------------------------------------------------------------------
    | Output directory for PanelMigrationGenerator. Null resolves to the app's
    | database/migrations at generation time.
    */
    'migrations' => [
        'path' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | extra_data jsonb escape hatch (global default; per-panel toggleable)
    |--------------------------------------------------------------------------
    */
    'extra_data' => [
        'enabled' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Message body normalisation + document bounds
    |--------------------------------------------------------------------------
    | max_length: maximum derived-plaintext body length enforced by
    |   NormalizeContent; 0 disables the limit.
    | max_nodes: hard ceiling on the number of nodes a `content` document may
    |   contain. ValidateContent rejects (content_invalid:too_many_nodes) BEFORE
    |   the deep walk to bound traversal cost (DoS guard); 0 disables.
    | max_content_bytes: hard ceiling on the serialized (JSON-encoded) `content`
    |   size in bytes. ValidateContent rejects (content_invalid:content_too_large)
    |   before traversal, and SendMessageRequest applies a matching `max` rule at
    |   the HTTP edge so oversized bodies are turned away early; 0 disables.
    | max_depth: hard ceiling on the NESTING depth of the `content` tree. The
    |   DocumentValidator rejects (content_invalid:max_depth_exceeded) once the
    |   walk descends past this many levels — mirrors the frontend cap so a
    |   deeply-nested-but-small doc can't pass the server yet break the client; 0
    |   disables.
    */
    'messages' => [
        'max_length' => 4000,
        'max_nodes' => 5000,
        'max_content_bytes' => 65536,
        'max_depth' => 64,
    ],

    /*
    |--------------------------------------------------------------------------
    | Attachment validation (ValidateAttachments pipe)
    |--------------------------------------------------------------------------
    | allowed_types: AttachmentType values; empty = allow all. max_size: bytes
    | per AttachmentType value plus a 'default'; 0 = unbounded. disk: the
    | filesystem disk FlysystemStorageDriver writes binaries to; null falls back
    | to the application's default disk (filesystems.default).
    */
    'attachments' => [
        'disk' => env('CHATOM_ATTACHMENTS_DISK'),
        'allowed_types' => [],
        'max_size' => [
            'default' => 25 * 1024 * 1024,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Cheap synchronous content filtering (ApplyContentFilters pipe)
    |--------------------------------------------------------------------------
    | A case-insensitive substring blocklist; empty = no-op. Heavier automod is
    | a driver concern (F4), not a config flag.
    */
    'content_filters' => [
        'blocklist' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Send pipeline (ADR-004) — the ordered stages of MessageService::send
    |--------------------------------------------------------------------------
    | Pipes before PersistMessage are synchronous and may reject the send.
    | ValidateContent first establishes the canonical `content` document (wrapping
    | a plain-string body for back-compat), validates it against the node schema
    | and derives the plaintext `body`. NormalizeContent then enforces the length
    | ceiling on that plaintext. The PersistMessage boundary stores the message;
    | PersistMentions then writes the parsed mention rows synchronously in the same
    | transaction, and AttachExtensions writes the typed child row for every
    | stateful (storage:child_table) extension node keyed by its instanceId — both
    | inside the send transaction. PersistAttachments writes one attachment row per
    | client-attached AttachmentData (its upload-validated meta stored as-is, not
    | re-probed), also inside the send transaction so the rows commit with their
    | message and are eager-loadable on read-back. The remaining pipes are
    | side-effects on the stored message. A channel type and a panel may append extra
    | pipes after these core steps without patching the package.
    |
    | SECURITY: ValidateContent is a MANDATORY base pipe. A panel pipeline-override
    | that drops it persists UNVALIDATED content (the size/node bounds, the node
    | allowlist and the link-protocol allowlist are all bypassed) — the same hazard
    | class as dropping AuthorizeSender. Override the pipeline to APPEND pipes, not
    | to remove ValidateContent.
    */
    'pipeline' => [
        'send_message' => [
            ValidateContent::class,
            NormalizeContent::class,
            ParseMentions::class,
            AuthorizeSender::class,
            ValidateAttachments::class,
            ApplyContentFilters::class,
            EnforceRateLimit::class,
            PersistMessage::class,
            PersistMentions::class,
            PersistAttachments::class,
            AttachExtensions::class,
            BroadcastMessage::class,
            TriggerWebhooks::class,
            NotifyOfflineMembers::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Webhook delivery — outbox relay HTTP fan-out (F10)
    |--------------------------------------------------------------------------
    | The reliable side-channel (distinct from low-latency realtime broadcast):
    | OutboxRelay drains pending outbox rows into per-endpoint WebhookDelivery
    | rows and dispatches DeliverWebhook jobs. Each job POSTs the signed payload
    | with at-least-once delivery — exponential backoff on failure, a dead-letter
    | terminal state after max_attempts, and endpoint auto-disable once an
    | endpoint accrues disable_after_failures consecutive dead deliveries.
    |
    | timeout: HTTP request timeout (seconds) for a single POST.
    | max_attempts: total tries before a delivery is parked as dead (DLQ).
    | backoff: per-retry delay in seconds, indexed by the just-failed attempt
    |   number (1-based); the last entry caps further retries.
    | disable_after_failures: consecutive endpoint failures that flip is_active off.
    | retention_days: age (days) past which dispatched outbox rows and terminal
    |   (delivered|dead) deliveries are pruned by chatom:prune.
    */
    'webhooks' => [
        'timeout' => env('CHATOM_WEBHOOK_TIMEOUT', 10),
        'lease_seconds' => env('CHATOM_WEBHOOK_LEASE_SECONDS', 40),
        'max_attempts' => env('CHATOM_WEBHOOK_MAX_ATTEMPTS', 5),
        'backoff' => [10, 30, 60, 300],
        'disable_after_failures' => env('CHATOM_WEBHOOK_DISABLE_AFTER', 10),
        'retention_days' => env('CHATOM_WEBHOOK_RETENTION_DAYS', 30),
        'replay_window_seconds' => env('CHATOM_WEBHOOK_REPLAY_WINDOW', 300),
        'rotation_window_seconds' => env('CHATOM_WEBHOOK_ROTATION_WINDOW', 86400),
        'max_redirects' => env('CHATOM_WEBHOOK_MAX_REDIRECTS', 3),
        'max_body_bytes' => env('CHATOM_WEBHOOK_MAX_BODY_BYTES', 262144),
    ],

    /*
    |--------------------------------------------------------------------------
    | Channel types — OVERRIDE / EXTEND surface (ADR-005)
    |--------------------------------------------------------------------------
    | A channel type is the behaviour/policy axis, strictly separate from a
    | panel (storage/isolation). The three built-in presets — messaging, team and
    | support — are the TYPED source of truth in Chatom\Support\ChannelTypePresets,
    | with grant matrices derived from the ChannelAction and MemberRole enums (no
    | magic strings, so an enum-case rename propagates). They need NOT be repeated
    | here.
    |
    | This map is where an application OVERRIDES a built-in preset or ADDS a custom
    | type. A key matching a built-in (messaging|team|support) replaces that preset
    | wholesale; a new key registers a new type. Arrays only, so the config stays
    | config-cache safe; each entry is hydrated via ChannelTypeDefinition::fromArray.
    | Grant keys are MemberRole values; grant values are ChannelAction values.
    |
    | Example — raise the support slow-mode floor and register a custom type:
    |
    | 'support' => [
    |     'typing_events' => true,
    |     'read_events' => true,
    |     'reactions' => false,
    |     'threads' => false,
    |     'attachments' => true,
    |     'slow_mode_seconds' => 15,
    |     'grants' => [
    |         'owner' => ['send_message', 'edit_own_message', 'delete_own_message',
    |             'delete_any_message', 'add_members', 'remove_members',
    |             'update_channel', 'pin_message', 'mute_members', 'add_reaction'],
    |         'moderator' => ['send_message', 'delete_any_message', 'mute_members'],
    |         'member' => ['send_message'],
    |         'guest' => ['send_message'],
    |     ],
    | ],
    | 'announcement' => [
    |     'reactions' => false,
    |     'attachments' => false,
    |     'grants' => [
    |         'owner' => ['send_message', 'update_channel', 'pin_message'],
    |         'member' => ['add_reaction'],
    |     ],
    | ],
    */
    'channel_types' => [],

    /*
    |--------------------------------------------------------------------------
    | Extension types (ADR, Part A1) — the document node allowlist
    |--------------------------------------------------------------------------
    | An extension is a typed custom node inside a message document. The in-core
    | built-ins (chatom.image, chatom.link-card) live in typed PHP
    | (Chatom\Support\ExtensionPresets); this block is the OVERRIDE/EXTEND
    | surface, hydrated on top of the presets into the ExtensionRegistry. A slug
    | matching a preset replaces it wholesale; a new slug adds a custom kind. The
    | registry doubles as the write-boundary allowlist: a document may only carry
    | a registered extension slug (content_invalid:extension_not_registered).
    |
    | Config-cache safe: every value is a scalar or an FQCN string — no closures.
    | Keys (per slug):
    |   version:          int schema version of the node (default 1).
    |   payload:          FQCN implementing Chatom\Contracts\Extensions\
    |                     ExtensionPayload; its rules() validate the node `data`.
    |                     Omit (null) for a payload-less node.
    |   interactive:      bool — does the node accept a server action round-trip?
    |                     An interactive kind REQUIRES a handler.
    |   storage:          child_table | inline | attachment.
    |   reference_policy: snapshot | reference | both (how a shared source is kept).
    |   handler:          FQCN implementing Chatom\Contracts\Extensions\
    |                     ExtensionHandler (interactive kinds only; Slice 6).
    |   node_kind:        block | inline.
    |   model:            FQCN of the typed child Eloquent model AttachExtensions
    |                     writes the instance row through (REQUIRED for a
    |                     storage:child_table kind, FORBIDDEN otherwise — its state
    |                     rides inline in the document node). The kind's own package
    |                     ships this model + its migration (PanelTablesBuilder::
    |                     createExtensionTable). Slice 4.
    |
    | Example — register a custom render-only inline badge and an interactive poll:
    |
    | 'acme.badge' => [
    |     'version' => 1,
    |     'payload' => \Acme\Chatom\BadgeData::class,
    |     'storage' => 'inline',
    |     'node_kind' => 'inline',
    | ],
    | 'chatom.poll' => [
    |     'version' => 1,
    |     'payload' => \Chatom\Poll\PollData::class,
    |     'interactive' => true,
    |     'storage' => 'child_table',
    |     'handler' => \Chatom\Poll\PollHandler::class,
    |     'model' => \Chatom\Poll\Models\PollExtension::class,
    | ],
    */
    'extensions' => [],

    /*
    |--------------------------------------------------------------------------
    | Interactive-extension action idempotency (Slice 6a, Part A5)
    |--------------------------------------------------------------------------
    | The action round-trip dedups a retried POST with a panel receipt. The client
    | key is the caller's idempotency key. The receipt target is the message,
    | instance, extension type and schema version. Action and value are in the
    | fingerprint: the same key with a different action or value conflicts and
    | writes nothing. Replay returns the actor projection and does not run the
    | handler again. Cache does not record completion.
    |
    | store and ttl remain in config for hosts that still set them. They are not
    | the completion authority and they are not receipt retention. A committed
    | key stays for the life of the panel storage boundary (D19). Fingerprint
    | version 1 is the only supported algorithm; config does not rewrite a
    | stored digest.
    */
    'idempotency' => [
        'store' => env('CHATOM_IDEMPOTENCY_STORE'),
        'ttl' => env('CHATOM_IDEMPOTENCY_TTL', 600),
    ],

    /*
    |--------------------------------------------------------------------------
    | Operations — telemetry and A24 audit recorders (D25)
    |--------------------------------------------------------------------------
    | Config-cache safe FQCN swap. The core default signal recorder is no-op;
    | audit persists privacy-safe rows on the application connection.
    */
    'operations' => [
        'signal_recorder' => NullSignalRecorder::class,
        'audit_recorder' => DatabaseAuditRecorder::class,
    ],

];
