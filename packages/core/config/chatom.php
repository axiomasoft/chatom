<?php

declare(strict_types=1);
use Chatom\Models\Attachment;
use Chatom\Models\Channel;
use Chatom\Models\ChannelMember;
use Chatom\Models\Mention;
use Chatom\Models\Message;
use Chatom\Models\OutboxMessage;
use Chatom\Models\Pin;
use Chatom\Models\Reaction;
use Chatom\Models\WebhookDelivery;
use Chatom\Models\WebhookEndpoint;
use Chatom\Panels\DefaultChatPanel;
use Chatom\Pipeline\Pipes\ApplyContentFilters;
use Chatom\Pipeline\Pipes\AuthorizeSender;
use Chatom\Pipeline\Pipes\BroadcastMessage;
use Chatom\Pipeline\Pipes\EnforceRateLimit;
use Chatom\Pipeline\Pipes\NormalizeContent;
use Chatom\Pipeline\Pipes\NotifyOfflineMembers;
use Chatom\Pipeline\Pipes\ParseMentions;
use Chatom\Pipeline\Pipes\PersistMessage;
use Chatom\Pipeline\Pipes\TriggerWebhooks;
use Chatom\Pipeline\Pipes\ValidateAttachments;
use Chatom\Schema\AutoIncrementIds;
use Chatom\Schema\UlidIds;
use Chatom\Schema\Uuid7Ids;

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
        'attachment' => Attachment::class,
        'pin' => Pin::class,
        'mention' => Mention::class,
        'outbox' => OutboxMessage::class,
        'webhook_endpoint' => WebhookEndpoint::class,
        'webhook_delivery' => WebhookDelivery::class,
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
        'broadcast' => env('CHATOM_BROADCAST', 'null'),     // echo|redis|null (Unit 10 ships echo)
        'storage' => env('CHATOM_STORAGE', 'flysystem'),    // flysystem|null
        'push' => env('CHATOM_PUSH', 'null'),               // null|...
        'search' => env('CHATOM_SEARCH', 'database'),       // database|null
        'presence' => env('CHATOM_PRESENCE', 'cache'),      // cache|array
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
    | Message body normalisation
    |--------------------------------------------------------------------------
    | Maximum body length enforced by NormalizeContent; 0 disables the limit.
    */
    'messages' => [
        'max_length' => 4000,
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
    | Send pipeline (ADR-004) — the 10 ordered stages of MessageService::send
    |--------------------------------------------------------------------------
    | Pipes before PersistMessage are synchronous and may reject the send; pipes
    | after it are side-effects on the stored message. A channel type and a panel
    | may append extra pipes after these core steps without patching the package.
    */
    'pipeline' => [
        'send_message' => [
            NormalizeContent::class,
            ParseMentions::class,
            AuthorizeSender::class,
            ValidateAttachments::class,
            ApplyContentFilters::class,
            EnforceRateLimit::class,
            PersistMessage::class,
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
        'max_attempts' => env('CHATOM_WEBHOOK_MAX_ATTEMPTS', 5),
        'backoff' => [10, 30, 60, 300],
        'disable_after_failures' => env('CHATOM_WEBHOOK_DISABLE_AFTER', 10),
        'retention_days' => env('CHATOM_WEBHOOK_RETENTION_DAYS', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Channel types — behaviour & policy presets (ADR-005)
    |--------------------------------------------------------------------------
    | A channel type is the behaviour/policy axis, strictly separate from a
    | panel (storage/isolation). Each preset carries ONLY cheap synchronous
    | flags (typing/read events, reactions, threads, attachments, slow-mode) and
    | the role->action grant matrix. Infra-dependent features (push, search,
    | automod) are NOT here — they are driver bindings (F4). Arrays only, so the
    | config stays config-cache safe; hydrated via ChannelTypeDefinition::fromArray.
    |
    | Grant keys are MemberRole values; grant values are ChannelAction values.
    */
    'channel_types' => [

        // Open social messaging: everyone talks, moderators police the room.
        'messaging' => [
            'typing_events' => true,
            'read_events' => true,
            'reactions' => true,
            'threads' => false,
            'attachments' => true,
            'slow_mode_seconds' => 0,
            'grants' => [
                'owner' => [
                    'send_message', 'edit_own_message', 'delete_own_message',
                    'delete_any_message', 'add_members', 'remove_members',
                    'update_channel', 'pin_message', 'mute_members', 'add_reaction',
                ],
                'moderator' => [
                    'send_message', 'edit_own_message', 'delete_own_message',
                    'delete_any_message', 'remove_members', 'pin_message',
                    'mute_members', 'add_reaction',
                ],
                'member' => [
                    'send_message', 'edit_own_message', 'delete_own_message',
                    'add_reaction',
                ],
                'guest' => [
                    'send_message', 'add_reaction',
                ],
            ],
        ],

        // Team space: like messaging, but members may also invite teammates.
        'team' => [
            'typing_events' => true,
            'read_events' => true,
            'reactions' => true,
            'threads' => true,
            'attachments' => true,
            'slow_mode_seconds' => 0,
            'grants' => [
                'owner' => [
                    'send_message', 'edit_own_message', 'delete_own_message',
                    'delete_any_message', 'add_members', 'remove_members',
                    'update_channel', 'pin_message', 'mute_members', 'add_reaction',
                ],
                'moderator' => [
                    'send_message', 'edit_own_message', 'delete_own_message',
                    'delete_any_message', 'add_members', 'remove_members',
                    'pin_message', 'mute_members', 'add_reaction',
                ],
                'member' => [
                    'send_message', 'edit_own_message', 'delete_own_message',
                    'add_members', 'add_reaction',
                ],
                'guest' => [
                    'send_message', 'add_reaction',
                ],
            ],
        ],

        // Support / helpdesk: moderators (agents) can remove any message and
        // throttle the room; a slow-mode floor curbs message floods.
        'support' => [
            'typing_events' => true,
            'read_events' => true,
            'reactions' => false,
            'threads' => false,
            'attachments' => true,
            'slow_mode_seconds' => 5,
            'grants' => [
                'owner' => [
                    'send_message', 'edit_own_message', 'delete_own_message',
                    'delete_any_message', 'add_members', 'remove_members',
                    'update_channel', 'pin_message', 'mute_members', 'add_reaction',
                ],
                'moderator' => [
                    'send_message', 'edit_own_message', 'delete_own_message',
                    'delete_any_message', 'remove_members', 'pin_message',
                    'mute_members', 'add_reaction',
                ],
                'member' => [
                    'send_message', 'edit_own_message', 'delete_own_message',
                ],
                'guest' => [
                    'send_message',
                ],
            ],
        ],

    ],

];
