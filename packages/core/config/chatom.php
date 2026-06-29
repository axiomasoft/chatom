<?php

declare(strict_types=1);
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
        'broadcast' => env('CHATOM_BROADCAST', 'echo'),   // echo|redis|null
        'storage' => env('CHATOM_STORAGE', 'flysystem'),  // flysystem|null
        'push' => env('CHATOM_PUSH', 'null'),             // null|...
        'search' => env('CHATOM_SEARCH', 'database'),     // database|null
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

    'default_panel' => null,

    /*
    |--------------------------------------------------------------------------
    | extra_data jsonb escape hatch (global default; per-panel toggleable)
    |--------------------------------------------------------------------------
    */
    'extra_data' => [
        'enabled' => true,
    ],

];
