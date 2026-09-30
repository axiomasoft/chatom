<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

use Chatom\Schema\Internal\Data\CompiledSchema;

/**
 * Journal/file state of every expected migration plus the orphans. Pure: the caller passes the journal (migrations
 * table) and the migration files the migrator sees. Table presence (missing-object/unexpected-object) is added by the
 * command from hasTable() on the space connection.
 *
 * States: applied · pending (file, no journal) · missing-file (neither; run chatom:schema:sync) ·
 * applied-without-file (journal, file deleted) · orphaned (chatom migration no longer expected).
 */
final class SchemaStatus
{
    public const string CHATOM_MIGRATION = '/^\d{4}_\d{2}_\d{2}_\d{6}_chatom_/';

    /**
     * @param  list<string>  $journal  migration names in the migrations table
     * @param  array<string, string>  $files  migration name => path
     * @return list<array{space: string, component: string, step: string, migration: string, state: string}>
     */
    public function rows(CompiledSchema $schema, array $journal, array $files, ?string $space = null): array
    {
        $ran = array_flip($journal);
        $rows = [];
        $expected = [];

        foreach ($schema->plan($space) as $step) {
            $expected[$step->migration] = true;
            $state = match (true) {
                isset($ran[$step->migration]) && isset($files[$step->migration]) => 'applied',
                isset($ran[$step->migration]) => 'applied-without-file',
                isset($files[$step->migration]) => 'pending',
                default => 'missing-file',
            };
            $rows[] = ['space' => $step->space, 'component' => $step->component, 'step' => $step->step, 'migration' => $step->migration, 'state' => $state];
        }

        if ($space === null) {
            $names = array_unique([...$journal, ...array_keys($files)]);
            sort($names);

            foreach ($names as $name) {
                if (preg_match(self::CHATOM_MIGRATION, $name) === 1 && ! isset($expected[$name])) {
                    $rows[] = ['space' => '?', 'component' => '?', 'step' => '?', 'migration' => $name, 'state' => 'orphaned'];
                }
            }
        }

        return $rows;
    }
}
