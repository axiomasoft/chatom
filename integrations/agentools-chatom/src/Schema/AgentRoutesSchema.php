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
 * DDL component and step for structural single-trigger routing (`agent_routes`),
 * per-channel SSE event logs (`channel_events`), and atomic delivery claims
 * (`agentools_delivery_receipts`).
 */
final class AgentRoutesSchema implements SchemaComponent, SchemaStep
{
    public const string COMPONENT_ID = 'agentools_routes';

    public const string STEP_ID = '2026_12_14_000001_create_agent_routes_and_channel_events';

    public const string ROUTES_TABLE = 'agent_routes';

    public const string CHANNEL_EVENTS_TABLE = 'channel_events';

    public const string DELIVERY_RECEIPTS_TABLE = 'agentools_delivery_receipts';

    /** @var non-empty-list<string> */
    public const array ALLOWED_ROUTES = ['outbox', 'capture'];

    /** @var non-empty-list<string> */
    public const array ALLOWED_EVENT_KINDS = ['message.created', 'message.hidden', 'turn.status'];

    /** @var non-empty-list<string> */
    public const array ALLOWED_RECEIPT_STATES = ['claimed', 'committed'];

    public function id(): string
    {
        return self::COMPONENT_ID;
    }

    public function tables(): array
    {
        return [self::ROUTES_TABLE, self::CHANNEL_EVENTS_TABLE, self::DELIVERY_RECEIPTS_TABLE];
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

        $schema->create(self::DELIVERY_RECEIPTS_TABLE, static function (Blueprint $table) use ($schema): void {
            $table->string('client_message_id', 128);
            $table->string('payload_hash', 64);
            $table->string('state', 16);
            $table->string('space_id', 64);
            $table->string('channel_id', 64);
            $table->string('message_id', 128)->nullable();
            $table->unsignedBigInteger('revision')->nullable();
            $table->primary(['client_message_id'], $schema->name(self::DELIVERY_RECEIPTS_TABLE, 'primary'));
            $schema->checkIn($table, 'state', self::ALLOWED_RECEIPT_STATES);
        });

        if ($schema->driver() === 'sqlite') {
            $this->registerSqliteCheckTriggers($schema);
        }
    }

    public function down(SpaceSchema $schema): void
    {
        if ($schema->driver() === 'sqlite') {
            $this->dropSqliteCheckTriggers($schema);
        }

        $schema->drop(self::DELIVERY_RECEIPTS_TABLE);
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

CREATE TABLE IF NOT EXISTS agentools_delivery_receipts (
    client_message_id TEXT NOT NULL PRIMARY KEY,
    payload_hash TEXT NOT NULL,
    state TEXT NOT NULL CHECK (state IN ('claimed', 'committed')),
    space_id TEXT NOT NULL,
    channel_id TEXT NOT NULL,
    message_id TEXT NULL,
    revision INTEGER NULL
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

CREATE TABLE IF NOT EXISTS agentools_delivery_receipts (
    client_message_id VARCHAR(128) NOT NULL PRIMARY KEY,
    payload_hash VARCHAR(64) NOT NULL,
    state VARCHAR(16) NOT NULL CHECK (state IN ('claimed', 'committed')),
    space_id VARCHAR(64) NOT NULL,
    channel_id VARCHAR(64) NOT NULL,
    message_id VARCHAR(128) NULL,
    revision BIGINT NULL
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

    /**
     * LiveSchemaWriter skips ALTER TABLE ADD CONSTRAINT CHECK on SQLite; enforce equivalent
     * row-level invariants via supported SpaceSchema::TRIGGER objects on INSERT and UPDATE.
     */
    private function registerSqliteCheckTriggers(SpaceSchema $schema): void
    {
        $routesTable = $schema->wrapTable(self::ROUTES_TABLE);
        $routesIns = $schema->name(self::ROUTES_TABLE, 'route_chk_ins');
        $routesUpd = $schema->name(self::ROUTES_TABLE, 'route_chk_upd');
        $routeCondition = "NEW.route NOT IN ('outbox', 'capture')";

        $schema->object(
            SpaceSchema::TRIGGER,
            $routesIns,
            self::ROUTES_TABLE,
            "CREATE TRIGGER \"{$routesIns}\" BEFORE INSERT ON {$routesTable} FOR EACH ROW WHEN {$routeCondition} BEGIN SELECT RAISE(ABORT, 'CHECK constraint failed: agent_routes.route'); END",
            "DROP TRIGGER IF EXISTS \"{$routesIns}\"",
        );
        $schema->object(
            SpaceSchema::TRIGGER,
            $routesUpd,
            self::ROUTES_TABLE,
            "CREATE TRIGGER \"{$routesUpd}\" BEFORE UPDATE OF route ON {$routesTable} FOR EACH ROW WHEN {$routeCondition} BEGIN SELECT RAISE(ABORT, 'CHECK constraint failed: agent_routes.route'); END",
            "DROP TRIGGER IF EXISTS \"{$routesUpd}\"",
        );

        $eventsTable = $schema->wrapTable(self::CHANNEL_EVENTS_TABLE);
        $eventsIns = $schema->name(self::CHANNEL_EVENTS_TABLE, 'ev_chk_ins');
        $eventsUpd = $schema->name(self::CHANNEL_EVENTS_TABLE, 'ev_chk_upd');
        $eventCondition = "NEW.event_seq <= 0 OR NEW.kind NOT IN ('message.created', 'message.hidden', 'turn.status')";

        $schema->object(
            SpaceSchema::TRIGGER,
            $eventsIns,
            self::CHANNEL_EVENTS_TABLE,
            "CREATE TRIGGER \"{$eventsIns}\" BEFORE INSERT ON {$eventsTable} FOR EACH ROW WHEN {$eventCondition} BEGIN SELECT RAISE(ABORT, 'CHECK constraint failed: channel_events'); END",
            "DROP TRIGGER IF EXISTS \"{$eventsIns}\"",
        );
        $schema->object(
            SpaceSchema::TRIGGER,
            $eventsUpd,
            self::CHANNEL_EVENTS_TABLE,
            "CREATE TRIGGER \"{$eventsUpd}\" BEFORE UPDATE OF event_seq, kind ON {$eventsTable} FOR EACH ROW WHEN {$eventCondition} BEGIN SELECT RAISE(ABORT, 'CHECK constraint failed: channel_events'); END",
            "DROP TRIGGER IF EXISTS \"{$eventsUpd}\"",
        );

        $receiptsTable = $schema->wrapTable(self::DELIVERY_RECEIPTS_TABLE);
        $receiptsIns = $schema->name(self::DELIVERY_RECEIPTS_TABLE, 'rcpt_chk_ins');
        $receiptsUpd = $schema->name(self::DELIVERY_RECEIPTS_TABLE, 'rcpt_chk_upd');
        $receiptCondition = "NEW.state NOT IN ('claimed', 'committed')";

        $schema->object(
            SpaceSchema::TRIGGER,
            $receiptsIns,
            self::DELIVERY_RECEIPTS_TABLE,
            "CREATE TRIGGER \"{$receiptsIns}\" BEFORE INSERT ON {$receiptsTable} FOR EACH ROW WHEN {$receiptCondition} BEGIN SELECT RAISE(ABORT, 'CHECK constraint failed: agentools_delivery_receipts.state'); END",
            "DROP TRIGGER IF EXISTS \"{$receiptsIns}\"",
        );
        $schema->object(
            SpaceSchema::TRIGGER,
            $receiptsUpd,
            self::DELIVERY_RECEIPTS_TABLE,
            "CREATE TRIGGER \"{$receiptsUpd}\" BEFORE UPDATE OF state ON {$receiptsTable} FOR EACH ROW WHEN {$receiptCondition} BEGIN SELECT RAISE(ABORT, 'CHECK constraint failed: agentools_delivery_receipts.state'); END",
            "DROP TRIGGER IF EXISTS \"{$receiptsUpd}\"",
        );
    }

    private function dropSqliteCheckTriggers(SpaceSchema $schema): void
    {
        foreach ([
            [self::DELIVERY_RECEIPTS_TABLE, 'rcpt_chk_upd'],
            [self::DELIVERY_RECEIPTS_TABLE, 'rcpt_chk_ins'],
            [self::CHANNEL_EVENTS_TABLE, 'ev_chk_upd'],
            [self::CHANNEL_EVENTS_TABLE, 'ev_chk_ins'],
            [self::ROUTES_TABLE, 'route_chk_upd'],
            [self::ROUTES_TABLE, 'route_chk_ins'],
        ] as [$logical, $suffix]) {
            $name = $schema->name($logical, $suffix);
            $schema->dropObject(SpaceSchema::TRIGGER, $name, $logical, "DROP TRIGGER IF EXISTS \"{$name}\"");
        }
    }
}
