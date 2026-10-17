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
 * applied-without-file (journal, file deleted) · installed-inactive (journal, no compiled owner: the module is not
 * in chatom.modules, its tables and rows stay) · orphaned (a chatom migration file that is no longer expected).
 */
final class SchemaStatus
{
    public const string CHATOM_MIGRATION = '/^\d{4}_\d{2}_\d{2}_\d{6}_chatom_/';

    /**
     * @param  list<string>  $journal  migration names in the migrations table
     * @param  array<string, string>  $files  migration name => path
     * @param  list<string>  $offeredSpaces  spaces of inactive modules (Plugins::offeredSpaces): their journal rows are installed-inactive
     * @return list<array{space: string, component: string, step: string, migration: string, state: string}>
     */
    public function rows(CompiledSchema $schema, array $journal, array $files, ?string $space = null, array $offeredSpaces = []): array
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
                if (preg_match(self::CHATOM_MIGRATION, $name) !== 1 || isset($expected[$name])) {
                    continue;
                }
                $owner = isset($ran[$name]) ? self::spaceOf($schema, $name, $offeredSpaces) : null;
                $rows[] = $owner === null
                    ? ['space' => '?', 'component' => '?', 'step' => '?', 'migration' => $name, 'state' => 'orphaned']
                    : ['space' => $owner, 'component' => '?', 'step' => '?', 'migration' => $name, 'state' => 'installed-inactive'];
            }
        }

        return $rows;
    }

    /**
     * Space ids that have installed steps no compiled component owns: an inactive module keeps its journal rows.
     *
     * @param  list<string>  $journal
     * @return list<string>
     */
    public function inactiveSpaces(CompiledSchema $schema, array $journal): array
    {
        $expected = [];

        foreach ($schema->plan() as $step) {
            $expected[$step->migration] = true;
        }
        $spaces = [];

        foreach ($journal as $name) {
            if (preg_match(self::CHATOM_MIGRATION, $name) === 1 && ! isset($expected[$name]) && ($owner = self::spaceOf($schema, $name)) !== null) {
                $spaces[$owner] = true;
            }
        }

        return array_keys($spaces);
    }

    /**
     * The compiled or offered space whose slug starts the name after `chatom_` (the longest slug wins), or null.
     *
     * @param  list<string>  $offeredSpaces
     */
    private static function spaceOf(CompiledSchema $schema, string $migration, array $offeredSpaces = []): ?string
    {
        $best = null;

        foreach ([...array_keys($schema->spaces), ...$offeredSpaces] as $id) {
            $slug = SchemaNames::spaceSlug($id);

            if (preg_match('/^\d{4}_\d{2}_\d{2}_\d{6}_chatom_'.preg_quote($slug, '/').'_/', $migration) === 1 && ($best === null || strlen($slug) > strlen(SchemaNames::spaceSlug($best)))) {
                $best = $id;
            }
        }

        return $best;
    }
}
