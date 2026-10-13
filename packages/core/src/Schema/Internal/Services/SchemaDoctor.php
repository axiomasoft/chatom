<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Exceptions\SchemaStateException;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\ExpectedSchema;
use Chatom\Schema\Internal\Data\PlannedStep;
use Chatom\Schema\Internal\Data\SchemaFinding;

/**
 * doctor (inspect), repair (record one step / accept a changed definition) and uninstall (plan the downs of one
 * component). Read-only except the journal row / space_state row the commands write after a successful check;
 * nothing here drops, alters or renames a database object on its own.
 */
final readonly class SchemaDoctor
{
    public function __construct(
        private CompiledSchema $schema,
        private SchemaStepRunner $runner,
        private SchemaInspector $inspector,
        private SchemaComparator $comparator,
    ) {}

    /**
     * @param  list<string>  $journal
     * @return list<SchemaFinding>
     */
    public function inspect(string $spaceId, array $journal, bool $withDrift = true): array
    {
        $space = $this->space($spaceId);
        $connection = $this->runner->connection($space);
        $findings = [];

        if ($withDrift) {
            $recorded = $this->runner->recordedFingerprint($space, $connection);

            if ($recorded !== null && $recorded !== $space->fingerprint()) {
                $findings[] = new SchemaFinding($space->databaseTable('space_state'), 'space-drift', $space->id, substr($space->fingerprint(), 0, 12), substr($recorded, 0, 12));
            }
        }

        $expected = $this->runner->record($space, $this->applied($space->id, $journal), $connection);
        $all = $this->inspector->tables($connection);
        $actual = $this->inspector->actual($connection, array_values(array_intersect($expected->tableNames(), $all)), $expected);

        $compared = $this->comparator->compare($expected, $actual, $connection->getDriverName(), $this->candidates($space, $all));

        // An inactive module keeps its tables: with installed steps no enabled component owns, a table nobody expects is
        // not a finding (chatom:schema:status reports the steps as installed-inactive).
        if (in_array($space->id, (new SchemaStatus)->inactiveSpaces($this->schema, $journal), true)) {
            $compared = array_values(array_filter($compared, static fn (SchemaFinding $finding): bool => $finding->kind !== 'unexpected-table'));
        }

        return [...$findings, ...$compared];
    }

    /**
     * Migration name to write into the journal when every object the step creates exists exactly as recorded.
     *
     * @param  list<string>  $journal
     */
    public function repairStep(string $spaceId, string $component, string $step, array $journal): string
    {
        $space = $this->space($spaceId);
        $planned = $this->schema->find($spaceId, $component, $step)
            ?? throw SchemaStateException::repairRefused("Space [{$spaceId}] has no step [{$component}/{$step}].");

        if (in_array($planned->migration, $journal, true)) {
            throw SchemaStateException::repairRefused("Step [{$component}/{$step}] of space [{$spaceId}] is already in the migrations journal.");
        }

        $connection = $this->runner->connection($space);
        $created = $this->runner->createdBy($space, $planned, $connection);

        if ($created === []) {
            throw SchemaStateException::repairRefused("Step [{$component}/{$step}] creates no table; repair records only steps whose objects can be verified.");
        }

        $expected = $this->runner->record($space, $this->upTo($spaceId, $planned), $connection);
        $scope = new ExpectedSchema;
        $scope->tables = array_intersect_key($expected->tables, array_flip($created));
        $actual = $this->inspector->actual($connection, array_values(array_intersect($created, $this->inspector->tables($connection))), $scope);
        $findings = $this->comparator->compare($scope, $actual, $connection->getDriverName());

        if ($findings !== []) {
            throw SchemaStateException::repairRefused(
                "Step [{$component}/{$step}] of space [{$spaceId}] does not match the database; fix or drop the objects by hand (they may hold data):\n - ".
                implode("\n - ", array_map(static fn (SchemaFinding $finding): string => $finding->line(), $findings)),
            );
        }

        return $planned->migration;
    }

    /**
     * Rewrites space_state after the operator changed the definition and renamed the objects: allowed only when the
     * database matches the new definition exactly.
     *
     * @param  list<string>  $journal
     */
    public function acceptDefinition(string $spaceId, array $journal): void
    {
        $space = $this->space($spaceId);
        $findings = $this->inspect($spaceId, $journal, withDrift: false);

        if ($findings !== []) {
            throw SchemaStateException::repairRefused(
                "Space [{$spaceId}] does not match its current definition:\n - ".implode("\n - ", array_map(static fn (SchemaFinding $finding): string => $finding->line(), $findings)),
            );
        }

        $connection = $this->runner->connection($space);
        $row = $space->stateRow();
        $connection->table($space->table('space_state'))->where('space', $space->id)->update([
            ...$row,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Applied steps of one component in reverse order, refusing while an applied component depends on it.
     *
     * @param  list<string>  $journal
     * @return list<PlannedStep>
     */
    public function uninstallPlan(string $spaceId, string $component, array $journal): array
    {
        $space = $this->space($spaceId);

        foreach ($this->schema->components as $id => $definition) {
            if (! in_array($component, $definition['depends_on'], true)) {
                continue;
            }

            foreach ($this->applied($spaceId, $journal) as $step) {
                if ($step->component === $id) {
                    throw SchemaStateException::repairRefused("Component [{$id}] is applied in space [{$spaceId}] and depends on [{$component}]; uninstall it first.");
                }
            }
        }

        $steps = array_values(array_filter($this->applied($spaceId, $journal), static fn (PlannedStep $step): bool => $step->component === $component));

        if ($steps !== []) {
            $this->runner->assertNoDrift($space, $this->runner->connection($space));
        }

        return array_reverse($steps);
    }

    /**
     * @param  list<string>  $journal
     * @return list<PlannedStep>
     */
    public function applied(string $spaceId, array $journal): array
    {
        $ran = array_flip($journal);

        return array_values(array_filter($this->schema->plan($spaceId), static fn (PlannedStep $step): bool => isset($ran[$step->migration])));
    }

    /** @return list<PlannedStep> */
    private function upTo(string $spaceId, PlannedStep $planned): array
    {
        $steps = [];

        foreach ($this->schema->plan($spaceId) as $step) {
            $steps[] = $step;

            if ($step->migration === $planned->migration) {
                break;
            }
        }

        return $steps;
    }

    /**
     * Existing tables named like this space's tables that no step expects: same connection prefix + table prefix,
     * excluding tables of other schema spaces whose longer prefix starts with ours (e.g. `chatom_forum_*` vs `chatom_*`).
     *
     * @param  list<string>  $all
     * @return list<string>
     */
    private function candidates(SchemaSpace $space, array $all): array
    {
        $mine = $space->connectionPrefix.$space->tablePrefix.'_';
        $others = [];

        foreach ($this->schema->spaces as $other) {
            if ($other->id === $space->id || $other->connection !== $space->connection) {
                continue;
            }

            $others[] = $other->connectionPrefix.$other->tablePrefix.'_';

            foreach (array_keys($other->tables) as $logical) {
                $others[] = $other->databaseTable($logical);
            }
        }

        return array_values(array_filter($all, static function (string $table) use ($mine, $others): bool {
            if (! str_starts_with($table, $mine)) {
                return false;
            }

            return array_all($others, fn (string $other): bool => strlen($other) <= strlen($mine) || ! str_starts_with($table, $other));
        }));
    }

    private function space(string $spaceId): SchemaSpace
    {
        return $this->schema->space($spaceId) ?? throw SchemaStateException::unknownSpace($spaceId, 'doctor');
    }
}
