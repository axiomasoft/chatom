<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

use Chatom\Schema\Internal\Data\ExpectedSchema;
use Chatom\Schema\Internal\Data\SchemaFinding;

/**
 * Expected (recorded steps) vs actual (introspection) for one space. Pure; the input `actual` is what SchemaInspector
 * collected. Compares tables, columns (full type via ColumnShape, nullability, collation), primary key, indexes and uniques by name,
 * foreign keys by name (by columns + referenced table on SQLite, which reports no FK names), and object definitions. Unsupported equivalence is a finding and always refuses repair.
 * Default values are not compared here (driver-specific rendering); fresh≡upgraded dumps cover them (P07.6).
 */
final class SchemaComparator
{
    /**
     * @param  array<string, array{columns: list<array<string, mixed>>, indexes: list<array<string, mixed>>, foreign_keys: list<array<string, mixed>>, objects: array<string, array{kind: string, definition: string, enforced?: bool}>}>  $actual  by database table name
     * @param  list<string>  $candidates  existing tables that belong to this space by name but are not expected
     * @return list<SchemaFinding>
     */
    public function compare(ExpectedSchema $expected, array $actual, string $driver, array $candidates = []): array
    {
        $findings = [];

        foreach ($expected->tables as $table => $want) {
            if (! isset($actual[$table])) {
                $findings[] = new SchemaFinding($table, 'missing-table', '*');

                continue;
            }

            $findings = [...$findings, ...$this->table($table, $want, $actual[$table], $driver)];
        }

        foreach ($candidates as $table) {
            if (! isset($expected->tables[$table])) {
                $findings[] = new SchemaFinding($table, 'unexpected-table', '*');
            }
        }

        usort($findings, static fn (SchemaFinding $a, SchemaFinding $b): int => strcmp($a->line(), $b->line()));

        return $findings;
    }

    /**
     * @param  array<string, mixed>  $want
     * @param  array{columns: list<array<string, mixed>>, indexes: list<array<string, mixed>>, foreign_keys: list<array<string, mixed>>, objects: array<string, array{kind: string, definition: string, enforced?: bool}>}  $have
     * @return list<SchemaFinding>
     */
    private function table(string $table, array $want, array $have, string $driver): array
    {
        $findings = [];
        $columns = [];

        foreach ($have['columns'] as $column) {
            $columns[(string) $column['name']] = $column;
        }

        foreach ($want['columns'] as $name => $column) {
            if (! isset($columns[$name])) {
                $findings[] = new SchemaFinding($table, 'missing-column', $name);

                continue;
            }

            $type = ColumnShape::expected($driver, $column);
            $actualType = ColumnShape::actual($driver, $columns[$name]);
            if ($type === null || $actualType === null || ColumnShape::unsupported($column) !== []) {
                $findings[] = new SchemaFinding($table, 'column-definition-unverified', $name);
            } elseif ($type !== $actualType) {
                $findings[] = new SchemaFinding($table, 'column-type', $name, $type, $actualType);
            }
            if (($column['autoIncrement'] ?? false) !== ($columns[$name]['auto_increment'] ?? false)) {
                $findings[] = new SchemaFinding($table, 'column-auto-increment', $name);
            }
            if (($columns[$name]['generation'] ?? null) !== null) {
                $findings[] = new SchemaFinding($table, 'column-definition-unverified', $name);
            }
            if (array_key_exists('effectiveCollation', $column) && $driver !== 'sqlite') {
                $collation = $columns[$name][$driver === 'pgsql' ? 'collation_identity' : 'collation'] ?? null;
                if ($column['effectiveCollation'] === null || $collation === null) {
                    $findings[] = new SchemaFinding($table, 'column-definition-unverified', $name);
                } elseif ($column['effectiveCollation'] !== $collation) {
                    $findings[] = new SchemaFinding($table, 'column-collation', $name, $column['effectiveCollation'], $collation);
                }
            }

            if ($column['nullable'] !== (bool) $columns[$name]['nullable']) {
                $findings[] = new SchemaFinding($table, 'column-nullable', $name, $column['nullable'] ? 'null' : 'not null', $columns[$name]['nullable'] ? 'null' : 'not null');
            }
        }

        foreach (array_diff_key($columns, $want['columns']) as $name => $unused) {
            $findings[] = new SchemaFinding($table, 'unexpected-column', (string) $name);
        }

        $primary = [];
        $indexes = [];

        foreach ($want['index_definitions'] ?? [] as $name => $definition) {
            $unknown = array_diff(array_keys($definition), ['name', 'index', 'columns', 'algorithm', 'operatorClass']);
            if ($unknown !== [] || ($definition['operatorClass'] ?? null) !== null || ! in_array($definition['algorithm'] ?? null, [null, 'btree'], true)) {
                $findings[] = new SchemaFinding($table, 'index-definition-unverified', $name);
            }
        }

        foreach ($have['indexes'] as $index) {
            if (($index['definition_verified'] ?? false) !== true) {
                $findings[] = new SchemaFinding($table, 'index-definition-unverified', (string) $index['name']);
            }
            if (($index['primary'] ?? false) === true) {
                $primary = array_values($index['columns']);

                continue;
            }

            $indexes[(string) $index['name']] = ['columns' => array_values($index['columns']), 'unique' => (bool) $index['unique']];
        }

        if ($primary !== $want['primary']) {
            $findings[] = new SchemaFinding($table, 'primary-key', '*', implode(',', $want['primary']), implode(',', $primary));
        }

        foreach ($want['indexes'] as $name => $index) {
            if (! isset($want['index_definitions'][$name])) {
                $findings[] = new SchemaFinding($table, 'index-definition-unverified', $name);
            }
            if (! isset($indexes[$name])) {
                $findings[] = new SchemaFinding($table, 'missing-index', $name);
            } elseif ($indexes[$name] !== $index) {
                $findings[] = new SchemaFinding($table, 'index-shape', $name, self::index($index), self::index($indexes[$name]));
            }
        }

        foreach (array_diff_key($indexes, $want['indexes']) as $name => $index) {
            $findings[] = new SchemaFinding($table, 'unexpected-index', (string) $name, '', self::index($index));
        }

        $findings = [...$findings, ...$this->foreignKeys($table, $want['foreign'], $have['foreign_keys'], $driver)];

        foreach ($want['objects'] as $name => $object) {
            $actual = $have['objects'][$name] ?? null;
            if ($actual === null || $actual['kind'] !== $object['kind']) {
                $findings[] = new SchemaFinding($table, 'missing-object', $name, $object['kind']);
                continue;
            }
            $definition = $object['kind'] === 'check' ? ObjectDefinition::check($object['definition']) : null;
            $actualDefinition = $actual['kind'] === 'check' ? ObjectDefinition::check($actual['definition']) : null;
            if ($definition === null || $actualDefinition === null || ($actual['modifiers_verified'] ?? false) !== true) {
                $findings[] = new SchemaFinding($table, 'object-definition-unverified', $name, $object['definition'], $actual['definition']);
            } elseif ($definition !== $actualDefinition || ($actual['enforced'] ?? false) !== true) {
                $findings[] = new SchemaFinding($table, 'object-definition', $name, $definition, $actualDefinition);
            }
        }

        foreach (array_diff_key($have['objects'], $want['objects']) as $name => $object) {
            $findings[] = new SchemaFinding($table, 'unexpected-object', (string) $name, '', $object['kind']);
        }

        return $findings;
    }

    /**
     * @param  array<string, array{columns: list<string>, on: string, references: list<string>, on_delete: string}>  $want
     * @param  list<array<string, mixed>>  $have
     * @return list<SchemaFinding>
     */
    private function foreignKeys(string $table, array $want, array $have, string $driver): array
    {
        $findings = [];
        $actual = [];

        foreach ($have as $key) {
            $shape = [
                'columns' => array_values($key['columns']),
                'on' => (string) $key['foreign_table'],
                'references' => array_values($key['foreign_columns']),
                'on_delete' => self::action($key['on_delete'] ?? null, $driver),
                'on_update' => self::action($key['on_update'] ?? null, $driver),
                'verified' => ($key['definition_verified'] ?? false) === true,
            ];
            // SQLite reports no constraint names: match by columns and referenced table instead.
            $actual[$driver === 'sqlite' ? self::signature($shape) : (string) $key['name']] = $shape;
        }

        $matched = [];

        foreach ($want as $name => $shape) {
            $key = $driver === 'sqlite' ? self::signature($shape) : $name;

            if (! isset($actual[$key])) {
                $findings[] = new SchemaFinding($table, 'missing-foreign-key', $name, self::foreign($shape));
            } else {
                $expected = self::expectedForeign($shape, $driver);
                $observed = $actual[$key];
                $verified = $observed['verified'];
                unset($observed['verified']);
                if ($expected === null || ! $verified || $observed['on_delete'] === null || $observed['on_update'] === null) {
                    $findings[] = new SchemaFinding($table, 'foreign-key-definition-unverified', $name);
                } elseif ($observed !== $expected) {
                    $findings[] = new SchemaFinding($table, 'foreign-key-shape', $name, self::foreign($expected), self::foreign($observed));
                }
            }

            $matched[$key] = true;
        }

        foreach (array_diff_key($actual, $matched) as $key => $shape) {
            $findings[] = new SchemaFinding($table, 'unexpected-foreign-key', (string) $key, '', self::foreign($shape));
        }

        return $findings;
    }

    private static function action(mixed $action, string $driver): ?string
    {
        if (! is_string($action)) { return null; }
        $action = strtolower($action);
        if (! in_array($action, ['no action', 'restrict', 'cascade', 'set null', 'set default'], true)) { return null; }
        // InnoDB has immediate constraints: RESTRICT and NO ACTION are equivalent.
        if ($driver === 'mysql' && $action === 'restrict') { return 'no action'; }
        if ($driver === 'mysql' && $action === 'set default') { return null; }
        return $action;
    }

    private static function expectedForeign(array $shape, string $driver): ?array
    {
        $definition = $shape['definition'] ?? null;
        if (! is_array($definition)) { return null; }
        $allowed = ['name', 'index', 'columns', 'on', 'references', 'onDelete', 'onUpdate', 'algorithm', 'operatorClass'];
        if (($definition['algorithm'] ?? null) !== null || ($definition['operatorClass'] ?? null) !== null) { return null; }
        if (array_diff(array_keys($definition), $allowed) !== []) { return null; }
        if (($definition['name'] ?? null) !== 'foreign') { return null; }
        $delete = self::action($shape['on_delete'] ?? null, $driver);
        $update = self::action($shape['on_update'] ?? null, $driver);
        if ($delete === null || $update === null) { return null; }
        return ['columns' => $shape['columns'], 'on' => $shape['on'], 'references' => $shape['references'], 'on_delete' => $delete, 'on_update' => $update];
    }

    /** @param  array{columns: list<string>, on: string, references: list<string>, on_delete: string}  $shape */
    private static function signature(array $shape): string
    {
        return implode(',', $shape['columns']).'->'.$shape['on'];
    }

    /** @param  array{columns: list<string>, on: string, references: list<string>, on_delete: string}  $shape */
    private static function foreign(array $shape): string
    {
        return '('.implode(',', $shape['columns']).') -> '.$shape['on'].'('.implode(',', $shape['references']).') on delete '.($shape['on_delete'] ?? '?').' on update '.($shape['on_update'] ?? '?');
    }

    /** @param  array{columns: list<string>, unique: bool}  $index */
    private static function index(array $index): string
    {
        return ($index['unique'] ? 'unique ' : '').'('.implode(',', $index['columns']).')';
    }
}
