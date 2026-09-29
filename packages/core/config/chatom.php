<?php

declare(strict_types=1);
use Chatom\Audit\Internal\DatabaseAuditRecorder;
use Chatom\Channels\Internal\Models\DefaultChannel;
use Chatom\Members\Internal\Models\DefaultChannelMember;
use Chatom\Mentions\Internal\Models\DefaultMention;
use Chatom\Messages\Internal\Models\DefaultMessage;
use Chatom\Messages\Internal\Pipeline\ApplyContentFilters;
use Chatom\Messages\Internal\Pipeline\AuthorizeSender;
use Chatom\Messages\Internal\Pipeline\BroadcastMessage;
use Chatom\Messages\Internal\Pipeline\EnforceRateLimit;
use Chatom\Messages\Internal\Pipeline\NormalizeContent;
use Chatom\Messages\Internal\Pipeline\NotifyOfflineMembers;
use Chatom\Messages\Internal\Pipeline\ParseMentions;
use Chatom\Messages\Internal\Pipeline\PersistExtensionNodeState;
use Chatom\Messages\Internal\Pipeline\PersistMentions;
use Chatom\Messages\Internal\Pipeline\PersistMessage;
use Chatom\Messages\Internal\Pipeline\RecordOutboxEvent;
use Chatom\Messages\Internal\Pipeline\ValidateContent;
use Chatom\Operations\Internal\Models\IdempotencyReceipt;
use Chatom\Pins\Internal\Models\DefaultPin;
use Chatom\Reactions\Internal\Models\DefaultReaction;
use Chatom\Schema\Internal\AutoIncrementIds;
use Chatom\Schema\Internal\UlidIds;
use Chatom\Schema\Internal\Uuid7Ids;
use Chatom\Spaces\Internal\DefaultSpaceProvider;
use Chatom\Telemetry\Internal\NullSignalRecorder;

return [
    // Explicit acceptance of unsafe settings in production.
    'unsafe' => [
        'allow_in_production' => env('CHATOM_ALLOW_UNSAFE', false),
    ],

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
    | Actor types and request authentication
    |--------------------------------------------------------------------------
    | Each provider owns one stable actor type. The built-in `user` provider uses
    | the configured model and Laravel's authenticated user. Applications may add
    | providers for bots or other actor tables; ids may overlap across types.
    */
    'actors' => [
        'providers' => [],
        'user_model' => env('CHATOM_USER_MODEL'),
        'default_type' => 'user',
    ],

    /*
    |--------------------------------------------------------------------------
    | Base (default-space) table names — shared schema (D12)
    |--------------------------------------------------------------------------
    | Migrations read these in runtime; spaces override per-entity via map (D3).
    */
    'table_names' => [
        'channels' => 'chatom_channels',
        'members' => 'chatom_members',
        'messages' => 'chatom_messages',
        'reactions' => 'chatom_reactions',
        'pins' => 'chatom_pins',
        'mentions' => 'chatom_mentions',
        'receipts' => 'chatom_receipts',
        'outbox' => 'chatom_outbox',
        'webhook_deliveries' => 'chatom_webhook_deliveries',
    ],

    /*
    |--------------------------------------------------------------------------
    | Default-space Eloquent models — swappable per entity (D3)
    |--------------------------------------------------------------------------
    | Relations resolve the related class through this map, so an application
    | may extend/replace a model without forking the package.
    */
    'models' => [
        'channel' => DefaultChannel::class,
        'member' => DefaultChannelMember::class,
        'message' => DefaultMessage::class,
        'reaction' => DefaultReaction::class,
        'pin' => DefaultPin::class,
        'mention' => DefaultMention::class,
        'receipt' => IdempotencyReceipt::class,
        'outbox' => 'Chatom\\Outbox\\Internal\\Models\\OutboxMessage',
    ],

    /*
    |--------------------------------------------------------------------------
    | Primary key strategy (default; per-space override at generation time)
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
        'broadcast' => env('CHATOM_BROADCAST', 'null'),     // echo|redis from chatom-broadcasting, else null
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
    | Spaces — list of ChatSpaceProvider FQCN (config-cache safe)
    |--------------------------------------------------------------------------
    | Compiled at boot by ConfigurationCompiler into an immutable
    | RuntimeDefinitions snapshot. Closures are forbidden here: they cannot
    | survive `php artisan config:cache`.
    */
    'spaces' => [],

    'default_space' => DefaultSpaceProvider::class,

    /*
    |--------------------------------------------------------------------------
    | Generated per-space migrations
    |--------------------------------------------------------------------------
    | Output directory for SpaceMigrationGenerator. Null resolves to the app's
    | database/migrations at generation time.
    */
    'migrations' => [
        'path' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | extra_data jsonb escape hatch (global default; per-space toggleable)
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
    | transaction, and PersistExtensionNodeState writes the typed child row for every
    | stateful (storage:child_table) extension node keyed by its instanceId — both
    | inside the send transaction. PersistAttachments writes one attachment row per
    | client-attached AttachmentData (its upload-validated meta stored as-is, not
    | re-probed), also inside the send transaction so the rows commit with their
    | message and are eager-loadable on read-back. The remaining pipes are
    | side-effects on the stored message. A channel type and a space may append extra
    | pipes after these core steps without patching the package.
    |
    | SECURITY: ValidateContent is a MANDATORY base pipe. A space pipeline-override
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
            ApplyContentFilters::class,
            EnforceRateLimit::class,
            PersistMessage::class,
            PersistMentions::class,
            PersistExtensionNodeState::class,
            BroadcastMessage::class,
            RecordOutboxEvent::class,
            NotifyOfflineMembers::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Channel types — OVERRIDE / EXTEND surface (ADR-005)
    |--------------------------------------------------------------------------
    | A channel type is the behaviour/policy axis, strictly separate from a
    | space (storage/isolation). The three built-in presets — messaging, team and
    | support — are the TYPED source of truth in Chatom\Channels\Internal\ChannelTypePresets,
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
    | built-ins (chatom.link-card) live in typed PHP
    | (Chatom\Documents\Internal\ExtensionPresets); this block is the OVERRIDE/EXTEND
    | surface, hydrated on top of the presets into the ExtensionRegistry. A slug
    | matching a preset replaces it wholesale; a new slug adds a custom kind. The
    | registry doubles as the write-boundary allowlist: a document may only carry
    | a registered extension slug (content_invalid:extension_not_registered).
    |
    | Config-cache safe: every value is a scalar or an FQCN string — no closures.
    | Keys (per slug):
    |   version:          int schema version of the node (default 1).
    |   payload:          FQCN implementing Chatom\Contracts\Extensions\
    |                     MessageNodePayload; its rules() validate the node `data`.
    |                     Omit (null) for a payload-less node.
    |   interactive:      bool — does the node accept a server action round-trip?
    |                     An interactive kind REQUIRES a handler.
    |   storage:          child_table | inline | attachment.
    |   reference_policy: snapshot | reference | both (how a shared source is kept).
    |   handler:          FQCN implementing Chatom\Contracts\Extensions\
    |                     ExtensionHandler (interactive kinds only; Slice 6).
    |   node_kind:        block | inline.
    |   model:            FQCN of the typed child Eloquent model PersistExtensionNodeState
    |                     writes the instance row through (REQUIRED for a
    |                     storage:child_table kind, FORBIDDEN otherwise — its state
    |                     rides inline in the document node). The kind's own package
    |                     ships this model + its migration (SpaceTablesBuilder::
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
    |     'model' => \Chatom\Poll\Models\Internal\PollExtension::class,
    | ],
    */
    'nodes' => [],

    /*
    |--------------------------------------------------------------------------
    | Interactive-action idempotency (Slice 6a, Part A5)
    |--------------------------------------------------------------------------
    | The action round-trip dedups a retried POST with a space receipt. The client
    | key is the caller's idempotency key. The receipt target is the message,
    | instance, extension type and schema version. Action and value are in the
    | fingerprint: the same key with a different action or value conflicts and
    | writes nothing. Replay returns the actor projection and does not run the
    | handler again. Cache does not record completion.
    |
    | store and ttl remain in config for hosts that still set them. They are not
    | the completion authority and they are not receipt retention. A committed
    | key stays for the life of the space storage boundary (D19). Fingerprint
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
