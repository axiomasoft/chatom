<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Services;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Exceptions\SchemaStateException;
use Chatom\Schema\Internal\Contracts\SchemaWriter;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\ExpectedSchema;
use Chatom\Schema\Internal\Data\PlannedStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Runs one planned step for StepMigration and replays steps for doctor/repair/status. The migrator has already
 * opened the transaction on the space connection when the grammar supports DDL transactions (PostgreSQL).
 */
final readonly class SchemaStepRunner
{
    /** The step that creates space_state; every later step checks the space against it. */
    public const string STATE_STEP = '2026_10_01_000001_create_space_state';

    public function __construct(
        private CompiledSchema $schema,
        private ConnectionResolverInterface $connections,
    ) {}

    /** Connection name for the migrator, or null for an unknown space (up() then reports it). */
    public function connectionFor(string $space): ?string
    {
        return $this->schema->space($space)?->connection;
    }

    public function up(string $space, string $component, string $step): void
    {
        [$target, $planned] = $this->resolve($space, $component, $step);
        $connection = $this->connection($target);

        if ($planned->step !== self::STATE_STEP) {
            $this->assertNoDrift($target, $connection);
        }

        $created = $this->createdBy($target, $planned, $connection);
        $present = array_values(array_filter($created, fn (string $table): bool => $connection->getSchemaBuilder()->hasTable(substr($table, strlen($connection->getTablePrefix())))));

        if ($present !== []) {
            throw SchemaStateException::objectsExist($space, $component, $step, implode(', ', $present));
        }

        $this->step($planned)->up($this->spaceSchema($target, $component, new LiveSchemaWriter($connection)));
    }

    /** The `down()` of one step, in a transaction where the grammar supports transactional DDL (PostgreSQL). */
    public function downAtomically(string $space, string $component, string $step): void
    {
        [$target] = $this->resolve($space, $component, $step);
        $connection = $this->connection($target);
        $work = fn () => $this->down($space, $component, $step);

        $connection->getSchemaBuilder();
        $connection->getSchemaGrammar()->supportsSchemaTransactions() ? $connection->transaction($work) : $work();
    }

    public function down(string $space, string $component, string $step): void
    {
        [$target, $planned] = $this->resolve($space, $component, $step);
        $connection = $this->connection($target);
        $recorded = $this->recordedFingerprint($target, $connection);

        // Verify a recorded definition; a space whose state was never recorded has nothing to drift from.
        if ($recorded !== null && $recorded !== $target->fingerprint()) {
            throw SchemaStateException::drift($target->id, $recorded, $target->fingerprint());
        }
        $this->step($planned)->down($this->spaceSchema($target, $component, new LiveSchemaWriter($connection)));
    }

    /**
     * Expected schema after the given steps (in migration order), recorded without touching the database.
     *
     * @param  list<PlannedStep>  $steps
     */
    public function record(SchemaSpace $space, array $steps, Connection $connection): ExpectedSchema
    {
        $writer = new RecordingSchemaWriter($connection);

        foreach ($steps as $planned) {
            $this->step($planned)->up($this->spaceSchema($space, $planned->component, $writer));
        }

        return $writer->schema;
    }

    /** @return list<string> database tables the step creates (tables after it minus tables before it) */
    public function createdBy(SchemaSpace $space, PlannedStep $planned, Connection $connection): array
    {
        $before = [];

        foreach ($this->schema->plan($space->id) as $candidate) {
            if ($candidate->migration === $planned->migration) {
                break;
            }

            $before[] = $candidate;
        }

        $old = $this->record($space, $before, $connection)->tableNames();
        $new = $this->record($space, [...$before, $planned], $connection)->tableNames();

        return array_values(array_diff($new, $old));
    }

    public function connection(SchemaSpace $space): Connection
    {
        /** @var Connection */
        return $this->connections->connection($space->connection);
    }

    public function assertNoDrift(SchemaSpace $space, Connection $connection): void
    {
        $recorded = $this->recordedFingerprint($space, $connection);

        if ($recorded === null) {
            throw SchemaStateException::coreMissing($space->id);
        }

        if ($recorded !== $space->fingerprint()) {
            throw SchemaStateException::drift($space->id, $recorded, $space->fingerprint());
        }
    }

    public function recordedFingerprint(SchemaSpace $space, Connection $connection): ?string
    {
        $table = $space->table('space_state');

        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return null;
        }

        $fingerprint = $connection->table($table)->where('space', $space->id)->value('fingerprint');

        return is_string($fingerprint) ? $fingerprint : null;
    }

    private function spaceSchema(SchemaSpace $space, string $component, SchemaWriter $writer): SpaceSchema
    {
        return SpaceSchemaFactory::make($space, $component, $this->schema->components[$component]['tables'], $this->schema->referenceable($component), $writer);
    }

    /** @return array{0: SchemaSpace, 1: PlannedStep} */
    private function resolve(string $space, string $component, string $step): array
    {
        $target = $this->schema->space($space);

        if (! $target instanceof SchemaSpace) {
            throw SchemaStateException::unknownSpace($space, "{$component}/{$step}");
        }

        if (! isset($this->schema->components[$component])) {
            throw SchemaStateException::componentUnavailable($space, $component, $step);
        }

        if (! isset($this->schema->components[$component]['steps'][$step])) {
            $replacement = $this->schema->components[$component]['retired'][$step] ?? null;

            throw $replacement === null
                ? SchemaStateException::unknownStep($component, $step)
                : SchemaStateException::retiredStep($component, $step, $replacement);
        }

        $planned = $this->schema->find($space, $component, $step);

        if (! $planned instanceof PlannedStep) {
            throw SchemaStateException::notApplicable($space, $component);
        }

        return [$target, $planned];
    }

    private function step(PlannedStep $planned): SchemaStep
    {
        return new ($planned->class);
    }
}
