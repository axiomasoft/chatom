<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Extraction;

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\SchemaPaths;
use Chatom\Tests\Fixtures\Schema\Populated\Crm\BigintDefaultSpace;
use Chatom\Tests\Fixtures\Schema\Populated\Crm\CrmSpace;
use Chatom\Tests\Fixtures\Schema\Populated\PopulatedBaseline;
use Chatom\Tests\Fixtures\Schema\Populated\PopulatedModules;
use Chatom\Tests\Support\Schema\SchemaDump;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The populated installation of the package extraction rehearsal: PopulatedBaseline
 * and PopulatedModules on a clean database of the current tree, with the runtime spaces the host declares for it
 * (default and crm on bigint ids). snapshot() is what tests/Fixtures/Relocation/populated.json records per engine:
 * snapshotted once before the first module moved, compared on every later tree.
 *
 * @phpstan-type Snapshot array{tables: array<string, array{table: string, count: int, rows: string, ddl: string}>, functions: string, journal: list<string>, wrappers: list<string>, locators: array<string, list<array<string, mixed>>>, fingerprints: array<string, list<string>>}
 */
final class RelocationInstallation
{
    public const string CONNECTION = PopulatedBaseline::CONNECTION;

    /** The snapshot is still the one of the tree before the first module moved: its directory keeps its name. */
    public const string FIXTURES = __DIR__.'/../../Fixtures/Relocation';

    /**
     * Reviewed forward steps after the snapshot. Only these are left out of the historical comparison; every other
     * table, row, DDL, journal row, wrapper, locator and fingerprint is compared as it was captured.
     *
     * @var array{tables: list<string>, journal: list<string>}
     */
    public const array ADDED_AFTER_SNAPSHOT = [
        'tables' => ['default.schema_registry', 'default.message_hides', 'crm.message_hides', 'forum.message_hides'],
        'journal' => [
            '2026_10_20_000001_chatom_default_registry_create_schema_registry',
            '2026_11_14_000001_chatom_crm_core_create_message_hides',
            '2026_11_14_000001_chatom_default_core_create_message_hides',
            '2026_11_14_000001_chatom_forum_core_create_message_hides',
            '2026_11_14_000102_chatom_crm_attachments_add_attachment_position',
            '2026_11_14_000102_chatom_default_attachments_add_attachment_position',
            '2026_11_14_000102_chatom_forum_attachments_add_attachment_position',
            '2026_11_14_000417_chatom_forum_forum_add_read_position',
            '2026_12_12_000001_chatom_crm_core_add_high_scale_core_indexes',
            '2026_12_12_000001_chatom_default_core_add_high_scale_core_indexes',
            '2026_12_12_000001_chatom_forum_core_add_high_scale_core_indexes',
            '2026_12_12_000201_chatom_crm_webhooks_add_high_scale_webhook_indexes',
            '2026_12_12_000201_chatom_default_webhooks_add_high_scale_webhook_indexes',
            '2026_12_12_000201_chatom_forum_webhooks_add_high_scale_webhook_indexes',
            '2026_12_12_000418_chatom_forum_forum_add_high_scale_forum_indexes',
        ],
    ];

    /** New nullable fields have no historical value; all other columns and catalog objects remain compared. */
    private const array ADDED_COLUMNS = [
        'attachments' => ['position'],
        'topic_user_state' => ['last_seen_message_id', 'last_seen_created_at'],
    ];

    /** New composite indexes added after the frozen baseline snapshot. */
    private const array ADDED_INDEXES = [
        'members' => ['actor_type_active_idx'],
        'outbox' => ['prune_idx'],
        'outbox_deliveries' => ['prune_idx'],
        'receipts' => ['prune_idx', 'delivery_intent_idx'],
        'webhook_endpoints' => ['space_active_idx'],
        'webhook_deliveries' => ['prune_idx', 'endpoint_status_idx'],
        'topics' => ['cat_hot_key_idx', 'cat_top_key_idx', 'rerank_chan_idx'],
        'flags' => ['open_queue_idx'],
        'search_projection_state' => ['chan_dest_idx'],
    ];

    /** Capture mode: `CHATOM_RELOCATION_CAPTURE=1` writes the snapshot instead of comparing with it (never in CI). */
    public const string CAPTURE_ENV = 'CHATOM_RELOCATION_CAPTURE';

    /** @var array<string, mixed> runtime configuration of the populated host */
    public const array RUNTIME = [
        'chatom.default_space' => BigintDefaultSpace::class,
        'chatom.spaces' => [CrmSpace::class],
        'chatom.actors.providers' => [RelocationActors::class],
    ];

    /**
     * Columns left out of the row hashes, by logical table, each with the writer that makes it differ between two
     * builds of the same installation.
     *
     * @var array<string, list<string>>
     */
    public const array INSTALL_TIME_COLUMNS = [
        // CreateSpaceState stamps the row with the wall clock of the first migrate (not the application clock).
        'space_state' => ['created_at', 'updated_at'],
    ];

    private function __construct(public readonly PopulatedBaseline $baseline, public readonly CompiledSchema $compiled) {}

    public static function build(Application $app): self
    {
        ChatomConfig::override(self::RUNTIME);
        $baseline = new PopulatedBaseline($app);
        $compiled = $baseline->install();
        $baseline->populate($compiled);
        (new PopulatedModules)->populate($compiled);
        self::resyncSequences();

        return new self($baseline, $compiled);
    }

    /** pgsql: rows are written with explicit ids, so a later insert of an operation would get id 1 again. */
    private static function resyncSequences(): void
    {
        $connection = DB::connection(self::CONNECTION);

        if ($connection->getDriverName() !== 'pgsql') {
            return;
        }

        foreach ($connection->select("select table_name from information_schema.columns where table_schema = current_schema() and column_name = 'id' and (is_identity = 'YES' or column_default like 'nextval%')") as $row) {
            $table = '"'.str_replace('"', '""', $row->table_name).'"';
            $connection->statement("select setval(pg_get_serial_sequence('{$table}', 'id'), coalesce((select max(id) from {$table}), 0) + 1, false)");
        }
    }

    /** Points a newly booted application at the wrapper files of this installation. */
    public function rebind(Application $app): void
    {
        ChatomConfig::override(self::RUNTIME);
        $app->instance(SchemaPaths::class, new SchemaPaths($this->baseline->directory()));
        $app->make('migrator')->path($this->baseline->directory());

        // The wrappers the test application wrote for its own spaces (the forum space) stay where the host keeps them.
        $application = sys_get_temp_dir().'/chatom-schema-'.getmypid();

        if (is_dir($application)) {
            $app->make('migrator')->path($application);
        }
    }

    public function tearDown(): void
    {
        $this->baseline->tearDown();
    }

    public static function capturing(): bool
    {
        if (getenv(self::CAPTURE_ENV) === '1') {
            throw new RuntimeException('Frozen relocation baselines are immutable; historical capture requires its original isolated source checkout.');
        }

        return false;
    }

    public static function engine(): string
    {
        return DB::connection(self::CONNECTION)->getDriverName();
    }

    /**
     * Rows, DDL, journal, wrapper names, stored file locators and space fingerprints of the installation: per logical
     * table of each space its row count, a sha256 of its canonical rows and a sha256 of its normalized DDL.
     *
     * @return Snapshot
     */
    public function snapshot(): array
    {
        $connection = DB::connection(self::CONNECTION);
        [$ddl, $functions] = self::ddl($connection);
        $tables = $locators = $fingerprints = [];

        foreach ($this->compiled->spaces as $id => $space) {
            foreach ($this->compiled->applicable[$id] as $component) {
                foreach ($this->compiled->components[$component]['tables'] as $logical) {
                    $local = $space->table($logical);
                    $rows = self::withoutInstallTime($logical, PopulatedBaseline::canonicalRows($connection, $local));
                    $tables["{$id}.{$logical}"] = [
                        'table' => $local,
                        'count' => count($rows),
                        'rows' => hash('sha256', implode("\n", $rows)),
                        'ddl' => hash('sha256', $ddl[$connection->getTablePrefix().$local] ?? throw new RuntimeException("No DDL for [{$local}].")),
                    ];
                }
            }

            if ($this->compiled->applies($id, 'attachments')) {
                $locators[$id] = array_map(
                    static fn (object $row): array => (array) $row,
                    $connection->table($space->table('attachments'))->orderBy('id')->get(['id', 'storage_driver', 'storage_key', 'url'])->all(),
                );
            }

            $fingerprints[$id] = array_map(strval(...), $connection->table($space->table('space_state'))->pluck('fingerprint')->all());
        }
        ksort($tables);

        $journal = array_map(strval(...), $connection->table('migrations')->orderBy('migration')->pluck('migration')->all());
        $wrappers = array_map(basename(...), glob($this->baseline->directory().'/*.php') ?: []);
        sort($wrappers);

        return [
            'tables' => $tables,
            'functions' => hash('sha256', $functions),
            'journal' => $journal,
            'wrappers' => $wrappers,
            'locators' => $locators,
            'fingerprints' => $fingerprints,
        ];
    }

    /**
     * The initial populated fixture predates the reviewed forward steps. Project only their empty/NULL additions for
     * comparison with the frozen accepted baseline (fixtures accepted-p55); snapshot() continues to compare every current row and catalog object on reinstall.
     *
     * @return Snapshot
     */
    public function historicalSnapshot(): array
    {
        $snapshot = $this->snapshot();
        $connection = DB::connection(self::CONNECTION);
        [$ddl] = self::ddl($connection);

        foreach (['default.message_hides', 'crm.message_hides', 'forum.message_hides'] as $key) {
            if (($snapshot['tables'][$key]['count'] ?? null) !== 0) {
                throw new RuntimeException("Historical relocation comparison requires an empty [{$key}].");
            }
        }
        foreach ($snapshot['tables'] as $key => &$table) {
            [, $logical] = explode('.', $key, 2);
            $columns = self::ADDED_COLUMNS[$logical] ?? [];
            $indexes = self::ADDED_INDEXES[$logical] ?? [];

            if ($columns === [] && $indexes === []) {
                continue;
            }

            if ($columns !== []) {
                $rows = self::withoutInstallTime($logical, PopulatedBaseline::canonicalRows($connection, $table['table']));
                $rows = array_map(static function (string $row) use ($columns, $key): string {
                    $values = json_decode($row, true, flags: JSON_THROW_ON_ERROR);
                    foreach ($columns as $column) {
                        if (! array_key_exists($column, $values) || $values[$column] !== null) {
                            throw new RuntimeException("Historical relocation comparison requires NULL [{$key}.{$column}].");
                        }
                        unset($values[$column]);
                    }

                    return json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                }, $rows);
                $table['rows'] = hash('sha256', implode("\n", $rows));
            }
            $table['ddl'] = hash('sha256', self::historicalDdl($ddl[$connection->getTablePrefix().$table['table']], $columns, $indexes));
        }
        unset($table);

        return self::withoutAddedAfterSnapshot($snapshot);
    }

    /**
     * The part of a snapshot that exists in the snapshot files: without what ADDED_AFTER_SNAPSHOT names.
     *
     * @param  Snapshot  $snapshot
     * @return Snapshot
     */
    public static function withoutAddedAfterSnapshot(array $snapshot): array
    {
        $snapshot['tables'] = array_diff_key($snapshot['tables'], array_flip(self::ADDED_AFTER_SNAPSHOT['tables']));
        $snapshot['journal'] = array_values(array_diff($snapshot['journal'], self::ADDED_AFTER_SNAPSHOT['journal']));
        $snapshot['wrappers'] = array_values(array_diff($snapshot['wrappers'], array_map(static fn (string $migration): string => $migration.'.php', self::ADDED_AFTER_SNAPSHOT['journal'])));

        return $snapshot;
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $indexes
     */
    private static function historicalDdl(string $ddl, array $columns, array $indexes = []): string
    {
        $found = [];
        $foundIndexes = [];
        $removedIndexNames = [];
        $foundCatalogIndexes = [];
        $lines = [];
        foreach (explode("\n", $ddl) as $line) {
            if ($columns !== [] && preg_match('/^  C ([a-z_]+) (.+)$/D', $line, $match) === 1 && in_array($match[1], $columns, true)) {
                $shape = json_decode($match[2], true, flags: JSON_THROW_ON_ERROR);

                if (($shape['nullable'] ?? null) !== true || ($shape['default'] ?? null) !== null || ($shape['generation'] ?? null) !== null) {
                    throw new RuntimeException('Unexpected forward column definition: '.$line);
                }
                $found[] = $match[1];

                continue;
            }

            if ($indexes !== [] && preg_match('/^  I ([a-z0-9_]+)\([^)]*\)(?:\[unique\])?$/D', $line, $match) === 1) {
                $matchedSuffix = null;
                foreach ($indexes as $suffix) {
                    if (str_ends_with($match[1], '_'.$suffix)) {
                        $matchedSuffix = $suffix;

                        break;
                    }
                }

                if ($matchedSuffix !== null) {
                    $foundIndexes[] = $matchedSuffix;
                    $removedIndexNames[$match[1]] = true;

                    continue;
                }
            }

            if (str_starts_with($line, '  D ')) {
                $catalog = json_decode(substr($line, 4), true, flags: JSON_THROW_ON_ERROR);

                if ($indexes !== [] && isset($catalog['name']) && is_string($catalog['name']) && isset($removedIndexNames[$catalog['name']])
                    && (($catalog['type'] ?? null) === 'index' || str_contains(strtoupper((string) ($catalog['definition'] ?? '')), ' INDEX '))) {
                    $foundCatalogIndexes[$catalog['name']] = true;

                    continue;
                }

                foreach (['sql', 'Create Table'] as $field) {
                    if (is_string($catalog[$field] ?? null) && str_starts_with(strtolower($catalog[$field]), 'create table')) {
                        foreach ($columns as $column) {
                            $type = match ($column) {
                                'position' => '(?:integer|int unsigned)',
                                'last_seen_message_id' => '(?:varchar(?:\\(36\\))?|char\\(36\\)|uuid)(?: COLLATE [a-z0-9_]+)?',
                                'last_seen_created_at' => '(?:datetime(?:\\(0\\))?|timestamp\\(0\\)(?: without time zone)?)',
                            };
                            $catalog[$field] = preg_replace('/,\\s*["`]'.preg_quote($column, '/').'["`] '.$type.'(?: DEFAULT NULL)?(?=[,)])/i', '', $catalog[$field], -1, $removed);

                            if ($removed !== 1) {
                                throw new RuntimeException("Unexpected forward CREATE TABLE column [{$column}]: ".$catalog[$field]);
                            }
                        }

                        if ($field === 'Create Table') {
                            foreach (array_keys($removedIndexNames) as $indexName) {
                                $catalog[$field] = preg_replace('/,\\s*KEY `'.preg_quote($indexName, '/').'` \\([^)]+\\)/i', '', $catalog[$field], -1, $removed);

                                if ($removed === 1) {
                                    $foundCatalogIndexes[$indexName] = true;
                                }
                            }
                        }
                    }
                }
                $line = '  D '.json_encode($catalog, JSON_THROW_ON_ERROR);
            }
            $lines[] = $line;
        }
        sort($found);
        sort($columns);

        if ($found !== $columns) {
            throw new RuntimeException('Missing or duplicate forward column catalog.');
        }

        sort($foundIndexes);
        sort($indexes);

        if ($foundIndexes !== $indexes || count($foundCatalogIndexes) !== count($indexes)) {
            throw new RuntimeException('Missing or duplicate forward index catalog.');
        }

        return implode("\n", $lines);
    }

    /**
     * @param  list<string>  $rows  canonical rows (JSON objects)
     * @return list<string>
     */
    private static function withoutInstallTime(string $logical, array $rows): array
    {
        $columns = self::INSTALL_TIME_COLUMNS[$logical] ?? [];

        if ($columns === []) {
            return $rows;
        }

        return array_map(static function (string $row) use ($columns): string {
            $values = json_decode($row, true, flags: JSON_THROW_ON_ERROR);

            return json_encode(array_diff_key(is_array($values) ? $values : [], array_flip($columns)), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }, $rows);
    }

    /**
     * Normalized DDL per physical table, and the database functions apart (PostgreSQL triggers).
     *
     * @return array{0: array<string, string>, 1: string}
     */
    private static function ddl(Connection $connection): array
    {
        $tables = [];
        $functions = '';
        $current = null;

        foreach (explode("\n", SchemaDump::normalize($connection, $connection->getTablePrefix())) as $line) {
            if (str_starts_with($line, '== ')) {
                $current = substr($line, 3);
                $tables[$current] = '';

                continue;
            }

            if (str_starts_with($line, '  FUNCTION ')) {
                $functions .= $line."\n";
            } elseif ($current !== null && $line !== '') {
                $tables[$current] .= $line."\n";
            }
        }

        return [$tables, $functions];
    }

    /** @return array<string, mixed> */
    public static function read(string $file): array
    {
        $path = self::FIXTURES.(in_array($file, ['populated.json', 'receipts.json'], true) ? '/accepted-p55' : '').'/'.$file;

        if (! is_file($path)) {
            throw new RuntimeException("The relocation snapshot has no [{$file}]: capture it with ".self::CAPTURE_ENV.'=1 on the tree before the first move.');
        }

        $bytes = (string) file_get_contents($path);

        if (in_array($file, ['populated.json', 'receipts.json'], true)) {
            $origin = json_decode((string) file_get_contents(self::FIXTURES.'/accepted-p55/origin.json'), true, flags: JSON_THROW_ON_ERROR);

            if (($origin['source_sha'] ?? null) !== '8cf36ee6a6c73829e7d85437eef441e98469e3a5'
                || ($origin['files'][$file] ?? null) !== hash('sha256', $bytes)) {
                throw new RuntimeException('Accepted relocation baseline source or content changed.');
            }
        }
        $decoded = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }

    /** Capture mode only: stores one engine's (or the shared) part of a snapshot file. */
    public static function write(string $file, ?string $engine, mixed $data): void
    {
        $path = self::FIXTURES.'/'.$file;
        $current = is_file($path) ? self::read($file) : [];

        if ($engine !== null) {
            $current[$engine] = $data;
            ksort($current);
        } else {
            $current = $data;
        }

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0o755, true);
        }

        file_put_contents($path, json_encode($current, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }
}
