<?php

declare(strict_types=1);

// Synthetic introspection inputs to the actual proposed comparator. No database is opened.
$root = dirname(__DIR__).'/P07-design/code/packages/core/src/Schema/';
spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'Chatom\\Schema\\';
    if (str_starts_with($class, $prefix)) {
        $file = $root.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

// RecordingSchemaWriter::apply() retains only type and nullable from varchar(64).
$expected = new Chatom\Schema\Internal\Data\ExpectedSchema;
$expected->tables['chatom_receipts'] = [
    'columns' => ['actor_id' => ['type' => 'string', 'nullable' => false]],
    'primary' => [], 'indexes' => [], 'foreign' => [], 'objects' => [],
];
$actual = ['chatom_receipts' => [
    'columns' => [['name' => 'actor_id', 'type_name' => 'varchar', 'type' => 'varchar(64)', 'nullable' => false]],
    'indexes' => [], 'foreign_keys' => [], 'objects' => [],
]];
$comparator = new Chatom\Schema\Internal\Services\SchemaComparator;
$clean = count($comparator->compare($expected, $actual, 'pgsql'));
$actual['chatom_receipts']['columns'][0]['type'] = 'varchar(1)';
$narrowed = count($comparator->compare($expected, $actual, 'pgsql'));
$actual['chatom_receipts']['columns'][0]['type_name'] = 'int4';
$differentType = count($comparator->compare($expected, $actual, 'pgsql'));

echo json_encode([
    'clean_findings' => $clean,
    'varchar64_to_varchar1_findings' => $narrowed,
    'varchar_to_integer_findings' => $differentType,
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;

// The probe succeeds only if it reproduced the blind spot AND the positive control detects a change.
exit($clean === 0 && $narrowed === 0 && $differentType === 1 ? 0 : 1);
