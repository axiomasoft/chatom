<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema\Populated;

use Chatom\Attachments\Internal\Schema\AttachmentsSchemaComponent;
use Chatom\Forum\Internal\Schema\ForumSchemaComponent;
use Chatom\Poll\Internal\Schema\PollSchemaComponent;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Internal\Components\AuditSchemaComponent;
use Chatom\Schema\Internal\Components\CoreSchemaComponent;
use Chatom\Schema\Internal\Components\RegistrySchemaComponent;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\SchemaPaths;
use Chatom\Schema\Internal\Services\ConnectionIdentity;
use Chatom\Schema\Internal\Services\SchemaCompiler;
use Chatom\Schema\Internal\Services\SchemaInspector;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Tests\Support\Schema\SchemaDump;
use Chatom\Webhooks\Internal\Schema\WebhooksSchemaComponent;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A populated consumer installation on the test connection, built through the real install path:
 *
 *  - `default`: bigint ids, the shipped default-space migrations (packages/<package>/database/migrations);
 *  - `crm`: bigint ids with the same row ids as default, its own prefix and a host table map, wrappers written by
 *    `chatom:schema:sync`;
 *  - `forum`: the forum space the test application already migrated (uuid7), with forum rows;
 *  - journal rows of the three retired steps, as an installation that ran a pre-freeze build has them.
 *
 * Everything is inserted with fixed values so a second run of the install commands can be compared row by row.
 */
final class PopulatedBaseline
{
    public const string CONNECTION = 'testing';

    public const string CRM = 'crm';

    /** @var array<string, string> logical table => physical table of the crm space (host table map) */
    public const array CRM_TABLES = ['messages' => 'crm_posts', 'members' => 'crm_roster'];

    /** Ledger rows of steps retired at the schema freeze; no file names them any more. */
    public const array RETIRED_JOURNAL = [
        '2026_10_07_000001_chatom_default_core_drop_reply_count',
        '2026_10_01_000301_chatom_default_poll_create_poll_extensions',
        '2026_10_03_000203_chatom_default_webhooks_replace_private_network_flag',
    ];

    /** Physical table prefixes the fixture owns; the forum space belongs to the test application. */
    public const array PREFIXES = ['chatom_', 'crm_'];

    /**
     * Columns a background service rewrites on its own schedule. None of the install commands touches a row, so the
     * list is empty; a column added here must name the service that writes it.
     *
     * @var array<string, list<string>>
     */
    public const array VOLATILE_COLUMNS = [];

    private const string AT = '2026-10-01 12:00:00';

    private const string FORUM_CHANNEL = '00000000-0000-7000-8000-000000000101';

    private const string FORUM_MESSAGE = '00000000-0000-7000-8000-000000000102';

    private ?CompiledSchema $booted = null;

    private ?string $directory = null;

    public function __construct(private readonly Application $app) {}

    /**
     * Binds the fixture schema and runs the consumer install: sync, migrate, then the retired ledger rows and the sync
     * that records them in the schema registry (what the first sync after an upgrade does).
     */
    public function install(): CompiledSchema
    {
        $this->booted = $this->app->make(CompiledSchema::class);
        $compiled = $this->compile();
        $this->app->instance(CompiledSchema::class, $compiled);
        $this->app->forgetInstance(SchemaStepRunner::class);

        $this->directory = sys_get_temp_dir().'/chatom-populated-'.getmypid().'-'.bin2hex(random_bytes(4));
        $this->app->instance(SchemaPaths::class, new SchemaPaths($this->directory));
        $this->app['migrator']->path($this->directory);

        self::call('chatom:schema:sync');
        self::call('migrate');

        $batch = (int) DB::connection(self::CONNECTION)->table('migrations')->min('batch');
        foreach (self::RETIRED_JOURNAL as $migration) {
            DB::connection(self::CONNECTION)->table('migrations')->insert(['migration' => $migration, 'batch' => $batch]);
        }
        self::call('chatom:schema:sync');

        return $compiled;
    }

    public function directory(): string
    {
        return $this->directory ?? throw new RuntimeException('The fixture is not installed.');
    }

    /** Inserts the rows: the same bigint ids in default and crm, forum rows in the forum space. */
    public function populate(CompiledSchema $compiled): void
    {
        foreach (['default', self::CRM] as $space) {
            $this->populateSpace($compiled, $space);
        }

        $this->populateForum($compiled);
    }

    /** Drops what the fixture created and gives the application its own schema back. */
    public function tearDown(): void
    {
        $connection = DB::connection(self::CONNECTION);

        foreach ((new SchemaInspector)->tables($connection) as $table) {
            if (str_starts_with($table, 'chatom_') && ! str_starts_with($table, 'chatom_forum_')) {
                SchemaDump::dropPrefixed($connection, $table);
            }
        }
        SchemaDump::dropPrefixed($connection, 'crm_');

        if ($connection->getSchemaBuilder()->hasTable('migrations')) {
            $connection->table('migrations')
                ->where(static fn ($query) => $query->where('migration', 'like', '%_chatom_default_%')->orWhere('migration', 'like', '%_chatom_crm_%'))
                ->delete();
        }

        foreach (['channels', 'members', 'messages', 'categories', 'tags', 'topics', 'topic_tags', 'message_votes', 'subscriptions', 'flags'] as $logical) {
            // Forum tables stay (the application rolls them back); only the fixture rows go.
            if ($connection->getSchemaBuilder()->hasTable('chatom_forum_'.$logical)) {
                $connection->table('chatom_forum_'.$logical)->delete();
            }
        }

        if ($this->booted !== null) {
            $this->app->instance(CompiledSchema::class, $this->booted);
            $this->app->forgetInstance(SchemaStepRunner::class);
        }

        if ($this->directory !== null) {
            (new Filesystem)->deleteDirectory($this->directory);
        }
    }

    public function compile(): CompiledSchema
    {
        $booted = $this->booted ?? $this->app->make(CompiledSchema::class);
        $forum = $booted->space('forum') ?? throw new RuntimeException('The test application has no forum space.');
        $config = config('database.connections.'.self::CONNECTION);
        $prefix = is_string($config['prefix'] ?? null) ? $config['prefix'] : '';

        return (new SchemaCompiler)->compile([
            new CoreSchemaComponent, new AuditSchemaComponent, new RegistrySchemaComponent, new AttachmentsSchemaComponent,
            new WebhooksSchemaComponent, new PollSchemaComponent, new ForumSchemaComponent('forum'),
        ], [
            new SchemaSpace('default', true, self::CONNECTION, $prefix, IdStrategy::Bigint, 'chatom'),
            new SchemaSpace(self::CRM, false, self::CONNECTION, $prefix, IdStrategy::Bigint, 'crm_chat', self::CRM_TABLES),
            $forum,
        ], [self::CONNECTION => ConnectionIdentity::of(self::CONNECTION, $config)]);
    }

    /** @return list<string> physical tables of the fixture and the forum space, sorted */
    public static function tables(Connection $connection): array
    {
        $tables = array_values(array_filter(
            (new SchemaInspector)->tables($connection),
            static fn (string $table): bool => array_filter(self::PREFIXES, static fn (string $prefix): bool => str_starts_with($table, $prefix)) !== [],
        ));
        sort($tables);

        return $tables;
    }

    /**
     * Everything a no-op reinstall must leave as it is: per table the row count and a sha256 over its canonical rows,
     * the introspected DDL of every fixture table, the migration journal and the generated wrapper files.
     *
     * @return array{counts: array<string, int>, hashes: array<string, string>, ddl: string, journal: list<string>, wrappers: array<string, string>}
     */
    public function snapshot(): array
    {
        $connection = DB::connection(self::CONNECTION);
        $counts = [];
        $hashes = [];

        foreach (self::tables($connection) as $table) {
            $local = substr($table, strlen($connection->getTablePrefix()));
            $rows = self::canonicalRows($connection, $local);
            $counts[$table] = count($rows);
            $hashes[$table] = hash('sha256', implode("\n", $rows));
        }

        $ddl = '';
        foreach (self::PREFIXES as $prefix) {
            $ddl .= SchemaDump::normalize($connection, $connection->getTablePrefix().$prefix);
        }

        $journal = array_map(
            static fn (object $row): string => $row->migration.' #'.$row->batch,
            $connection->table('migrations')->orderBy('migration')->get(['migration', 'batch'])->all(),
        );

        $wrappers = [];
        foreach (glob($this->directory().'/*.php') ?: [] as $file) {
            $wrappers[basename($file)] = (string) hash_file('sha256', $file);
        }
        ksort($wrappers);

        return ['counts' => $counts, 'hashes' => $hashes, 'ddl' => $ddl, 'journal' => $journal, 'wrappers' => $wrappers];
    }

    /**
     * Rows ordered by the primary key (by every column without one), each encoded with sorted keys: booleans and
     * numbers as strings, JSON documents with sorted object keys, bytes that are not UTF-8 as hex.
     *
     * @return list<string>
     */
    public static function canonicalRows(Connection $connection, string $table): array
    {
        $builder = $connection->getSchemaBuilder();
        $columns = array_column($builder->getColumns($table), 'type_name', 'name');
        $json = array_keys(array_filter($columns, static fn (string $type): bool => in_array(strtolower($type), ['json', 'jsonb'], true)));
        $primary = array_values(array_filter($builder->getIndexes($table), static fn (array $index): bool => $index['primary']))[0]['columns'] ?? array_keys($columns);
        $volatile = self::VOLATILE_COLUMNS[$table] ?? [];

        $query = $connection->table($table);
        foreach ($primary as $column) {
            $query->orderBy($column);
        }

        $out = [];
        foreach ($query->get() as $row) {
            $values = [];
            foreach ((array) $row as $column => $value) {
                if (in_array($column, $volatile, true)) {
                    continue;
                }
                $values[$column] = match (true) {
                    $value === null => null,
                    in_array($column, $json, true) => self::canonicalJson((string) $value),
                    is_bool($value) => $value ? '1' : '0',
                    is_string($value) && ! mb_check_encoding($value, 'UTF-8') => 'hex:'.bin2hex($value),
                    default => (string) $value,
                };
            }
            ksort($values);
            $out[] = json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return $out;
    }

    private static function canonicalJson(string $value): string
    {
        $decoded = json_decode($value, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return $value;
        }
        $sort = static function (mixed $node) use (&$sort): mixed {
            if (! is_array($node)) {
                return $node;
            }

            if (! array_is_list($node)) {
                ksort($node);
            }

            return array_map($sort, $node);
        };

        return json_encode($sort($decoded), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function populateSpace(CompiledSchema $compiled, string $spaceId): void
    {
        $space = $compiled->space($spaceId) ?? throw new RuntimeException("No space [{$spaceId}].");
        $db = DB::connection(self::CONNECTION);
        $rows = [
            'channels' => ['id' => 1, 'type' => 'messaging', 'name' => 'general', 'title' => 'General', 'created_by_type' => 'user', 'created_by_id' => '1', 'settings' => '{"b":1,"a":{"d":2,"c":3}}', 'frozen' => false, 'revision' => 3, 'next_message_position' => 1, 'last_message_id' => 1, 'last_message_at' => self::AT, 'member_count' => 1, 'created_at' => self::AT, 'updated_at' => self::AT],
            'members' => ['id' => 1, 'channel_id' => 1, 'actor_type' => 'user', 'actor_id' => '1', 'channel_role' => 'owner', 'revision' => 1, 'joined_at' => self::AT, 'last_read_message_id' => 1, 'last_read_at' => self::AT, 'last_read_position' => 1, 'notifications' => true, 'created_at' => self::AT, 'updated_at' => self::AT],
            'messages' => ['id' => 1, 'channel_id' => 1, 'position' => 1, 'position_source' => 'commit', 'revision' => 2, 'sender_type' => 'user', 'sender_id' => '1', 'type' => 'regular', 'content' => '{"type":"doc","content":[{"type":"paragraph","content":[{"type":"text","text":"hello"}]}]}', 'body' => 'hello', 'status' => 'sent', 'silent' => false, 'client_message_id' => 'client-1', 'reaction_summary' => '{"👍":1}', 'created_at' => self::AT, 'updated_at' => self::AT],
            'reactions' => ['id' => 1, 'message_id' => 1, 'actor_type' => 'user', 'actor_id' => '1', 'emoji' => '👍', 'created_at' => self::AT],
            'pins' => ['id' => 1, 'channel_id' => 1, 'message_id' => 1, 'pinned_by_type' => 'user', 'pinned_by_id' => '1', 'pinned_at' => self::AT],
            'mentions' => ['id' => 1, 'message_id' => 1, 'actor_type' => 'user', 'actor_id' => '2', 'created_at' => self::AT],
            'receipts' => ['actor_type' => 'user', 'actor_id' => '1', 'operation' => 'send_message', 'target_key' => 'channel:1', 'client_key' => 'client-1', 'fingerprint_version' => 1, 'fingerprint' => str_repeat('a', 64), 'state' => 'committed', 'outcome' => 'created', 'resource_type' => 'message', 'resource_id' => '1', 'delivery_intent_id' => 'message.created:op-1', 'retention' => 'active', 'attempt' => 1, 'created_at' => self::AT, 'updated_at' => self::AT],
            'outbox' => ['id' => 1, 'event_id' => 'evt-'.$spaceId.'-1', 'space' => $spaceId, 'event' => 'message.created', 'payload' => '{"message_id":"1"}', 'available_at' => self::AT, 'attempts' => 0, 'status' => 'pending', 'created_at' => self::AT, 'updated_at' => self::AT],
            'audit_records' => ['id' => '00000000-0000-7000-8000-000000000001', 'action' => 'channel.create', 'actor_type' => 'user', 'actor_id' => '1', 'target' => '{"channel":"1"}', 'outcome' => 'allowed', 'occurred_at' => self::AT],
            'attachments' => ['id' => 1, 'message_id' => 1, 'channel_id' => 1, 'actor_type' => 'user', 'actor_id' => '1', 'type' => 'image', 'url' => 'https://cdn.example.test/a.png', 'size_bytes' => 10, 'name' => 'a.png', 'meta' => '{"width":1,"height":1}', 'state' => 'finalized', 'storage_key' => 'chatom/a.png', 'storage_driver' => 'flysystem', 'created_at' => self::AT, 'updated_at' => self::AT],
            'polls' => ['id' => 1, 'message_id' => 1, 'instance_id' => 'poll-1', 'version' => 1, 'data' => '{"question":"Q","options":[{"id":"a"},{"id":"b"}]}', 'created_at' => self::AT, 'updated_at' => self::AT],
            'poll_votes' => ['id' => 1, 'poll_instance_id' => 1, 'actor_type' => 'user', 'actor_id' => '1', 'option_id' => 'a', 'created_at' => self::AT],
            'webhook_endpoints' => ['id' => 1, 'url' => 'https://hooks.example.test/in', 'events' => '["message.created"]', 'signing_secret' => 'enc:v1:c2VjcmV0', 'previous_signing_secret' => 'enc:v1:b2xk', 'secret_version' => 2, 'previous_secret_version' => 1, 'previous_secret_expires_at' => self::AT, 'is_active' => true, 'revision' => 2, 'space' => $spaceId, 'delivery_scope' => 'storage', 'failure_count' => 0, 'created_at' => self::AT, 'updated_at' => self::AT],
            'webhook_deliveries' => ['id' => 1, 'endpoint_id' => 1, 'event_id' => 'evt-'.$spaceId.'-1', 'destination_revision' => '2', 'event' => 'message.created', 'payload' => '{"id":"evt-1"}', 'status' => 'delivered', 'attempts' => 1, 'created_at' => self::AT, 'updated_at' => self::AT],
        ];

        $tables = [];
        foreach ($compiled->applicable[$spaceId] as $component) {
            $tables = [...$tables, ...$compiled->components[$component]['tables']];
        }

        foreach ($rows as $logical => $row) {
            if (in_array($logical, $tables, true)) {
                $db->table($space->table($logical))->insert($row);
            }
        }
    }

    private function populateForum(CompiledSchema $compiled): void
    {
        $space = $compiled->space('forum') ?? throw new RuntimeException('No forum space.');
        $db = DB::connection(self::CONNECTION);
        $id = static fn (int $n): string => sprintf('00000000-0000-7000-8000-%012d', $n);
        $rows = [
            'channels' => ['id' => self::FORUM_CHANNEL, 'type' => 'forum_topic', 'title' => 'Topic', 'created_by_type' => 'user', 'created_by_id' => '1', 'frozen' => false, 'revision' => 1, 'next_message_position' => 1, 'member_count' => 1, 'created_at' => self::AT, 'updated_at' => self::AT],
            'members' => ['id' => $id(103), 'channel_id' => self::FORUM_CHANNEL, 'actor_type' => 'user', 'actor_id' => '1', 'channel_role' => 'owner', 'revision' => 1, 'joined_at' => self::AT, 'notifications' => true, 'created_at' => self::AT, 'updated_at' => self::AT],
            'messages' => ['id' => self::FORUM_MESSAGE, 'channel_id' => self::FORUM_CHANNEL, 'position' => 1, 'position_source' => 'commit', 'revision' => 1, 'sender_type' => 'user', 'sender_id' => '1', 'type' => 'regular', 'body' => 'first post', 'status' => 'sent', 'silent' => false, 'created_at' => self::AT, 'updated_at' => self::AT],
            'categories' => ['id' => $id(104), 'slug' => 'general', 'title' => 'General', 'position' => 0, 'created_at' => self::AT, 'updated_at' => self::AT],
            'tags' => ['id' => $id(105), 'slug' => 'howto', 'title' => 'How-to', 'type' => 'topic_type', 'is_restricted' => false, 'created_at' => self::AT, 'updated_at' => self::AT],
            'topics' => ['channel_id' => self::FORUM_CHANNEL, 'slug' => 'topic', 'first_message_id' => self::FORUM_MESSAGE, 'forum_mode' => 'flat', 'view_count' => 7, 'category_id' => $id(104), 'hot_score' => 1.5, 'top_score' => 0.25, 'needs_rerank' => false, 'created_at' => self::AT, 'updated_at' => self::AT],
            'topic_tags' => ['channel_id' => self::FORUM_CHANNEL, 'tag_id' => $id(105)],
            'message_votes' => ['message_id' => self::FORUM_MESSAGE, 'member_type' => 'user', 'member_id' => '1', 'vote' => 1, 'created_at' => self::AT, 'updated_at' => self::AT],
            'subscriptions' => ['id' => $id(106), 'member_type' => 'user', 'member_id' => '1', 'target_type' => 'topic', 'target_id' => self::FORUM_CHANNEL, 'level' => 'watching', 'created_at' => self::AT, 'updated_at' => self::AT],
            'flags' => ['id' => $id(107), 'message_id' => self::FORUM_MESSAGE, 'flagger_member_type' => 'user', 'flagger_member_id' => '2', 'reason' => 'spam', 'created_at' => self::AT, 'updated_at' => self::AT],
        ];

        foreach ($rows as $logical => $row) {
            $db->table($space->table($logical))->insert($row);
        }
    }

    private static function call(string $command): void
    {
        $code = Artisan::call($command);

        if ($code !== 0) {
            throw new RuntimeException("{$command} failed ({$code}): ".Artisan::output());
        }
    }
}
