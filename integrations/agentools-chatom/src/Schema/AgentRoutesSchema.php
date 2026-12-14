<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Schema;

use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use PDO;

/**
 * DDL component and step for structural single-trigger routing (`agent_routes`)
 * and per-channel SSE event logs (`channel_events`).
 */
final class AgentRoutesSchema implements SchemaComponent, SchemaStep
{
    public const string COMPONENT_ID = 'agentools_routes';

    public const string STEP_ID = '2026_12_14_000001_create_agent_routes_and_channel_events';

    public const string ROUTES_TABLE = 'agent_routes';

    public const string CHANNEL_EVENTS_TABLE = 'channel_events';

    /** @var non-empty-list<string> */
    public const array ALLOWED_ROUTES = ['outbox', 'capture'];

    /** @var non-empty-list<string> */
    public const array ALLOWED_EVENT_KINDS = ['message.created', 'message.hidden', 'turn.status'];

    public function id(): string
    {
        return self::COMPONENT_ID;
    }

    public function tables(): array
    {
        return [self::ROUTES_TABLE, self::CHANNEL_EVENTS_TABLE];
    }

    public function steps(): array
    {
        return [self::STEP_ID => self::class];
    }

    public function dependsOn(): array
    {
        return ['core'];
    }

    public function appliesTo(SchemaSpace $space): bool
    {
        return true;
    }

    public function up(SpaceSchema $schema): void
    {
        $schema->create(self::ROUTES_TABLE, static function (Blueprint $table) use ($schema): void {
            $table->string('bot_id', 64);
            $table->string('channel_id', 64);
            $table->string('route', 16);
            $table->primary(['bot_id', 'channel_id'], $schema->name(self::ROUTES_TABLE, 'primary'));
            $schema->checkIn($table, 'route', self::ALLOWED_ROUTES);
        });

        $schema->create(self::CHANNEL_EVENTS_TABLE, static function (Blueprint $table) use ($schema): void {
            $table->string('channel_id', 64);
            $table->unsignedBigInteger('event_seq');
            $table->string('kind', 32);
            $table->string('payload_ref', 191);
            $table->primary(['channel_id', 'event_seq'], $schema->name(self::CHANNEL_EVENTS_TABLE, 'primary'));
            $schema->check($table, 'event_seq_check', 'event_seq > 0');
            $schema->checkIn($table, 'kind', self::ALLOWED_EVENT_KINDS);
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop(self::CHANNEL_EVENTS_TABLE);
        $schema->drop(self::ROUTES_TABLE);
    }

    public static function sqliteDdl(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS agent_routes (
    bot_id TEXT NOT NULL,
    channel_id TEXT NOT NULL,
    route TEXT NOT NULL CHECK (route IN ('outbox', 'capture')),
    PRIMARY KEY (bot_id, channel_id)
);

CREATE TABLE IF NOT EXISTS channel_events (
    channel_id TEXT NOT NULL,
    event_seq INTEGER NOT NULL CHECK (event_seq > 0),
    kind TEXT NOT NULL CHECK (kind IN ('message.created', 'message.hidden', 'turn.status')),
    payload_ref TEXT NOT NULL,
    PRIMARY KEY (channel_id, event_seq)
);
SQL;
    }

    public static function postgresDdl(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS agent_routes (
    bot_id VARCHAR(64) NOT NULL,
    channel_id VARCHAR(64) NOT NULL,
    route VARCHAR(16) NOT NULL CHECK (route IN ('outbox', 'capture')),
    PRIMARY KEY (bot_id, channel_id)
);

CREATE TABLE IF NOT EXISTS channel_events (
    channel_id VARCHAR(64) NOT NULL,
    event_seq BIGINT NOT NULL CHECK (event_seq > 0),
    kind VARCHAR(32) NOT NULL CHECK (kind IN ('message.created', 'message.hidden', 'turn.status')),
    payload_ref VARCHAR(191) NOT NULL,
    PRIMARY KEY (channel_id, event_seq)
);
SQL;
    }

    public static function installOnPdo(PDO $pdo): void
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $ddl = $driver === 'pgsql' ? self::postgresDdl() : self::sqliteDdl();

        foreach (array_filter(array_map('trim', explode(';', $ddl))) as $statement) {
            $pdo->exec($statement);
        }
    }
}
