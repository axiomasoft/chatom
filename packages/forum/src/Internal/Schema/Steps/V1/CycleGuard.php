<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema\Steps\V1;

use Chatom\Schema\SpaceSchema;

/**
 * PostgreSQL trigger rejecting a parent that would close a cycle in a self-referencing tree. Part of the V1 steps and
 * frozen with them: a later change is a new step with its own copy (never edit this file after release).
 */
final class CycleGuard
{
    public static function create(SpaceSchema $schema, string $logical): void
    {
        if ($schema->driver() !== 'pgsql') {
            return;
        }

        $function = $schema->name($logical, 'cycle_guard');
        $trigger = $schema->name($logical, 'cycle_guard_trg');
        $table = $schema->wrapTable($logical);
        $lock = crc32($schema->table($logical)) & 0x7FFFFFFF;

        $schema->object(SpaceSchema::FUNCTION, $function, $logical, <<<SQL
CREATE OR REPLACE FUNCTION "{$function}"() RETURNS trigger AS \$guard\$
BEGIN
    IF NEW.parent_id IS NULL THEN
        RETURN NEW;
    END IF;

    PERFORM pg_advisory_xact_lock(5361, {$lock});

    IF EXISTS (
        WITH RECURSIVE ancestors AS (
            SELECT id, parent_id FROM {$table} WHERE id = NEW.parent_id
            UNION
            SELECT parent.id, parent.parent_id
            FROM {$table} AS parent
            JOIN ancestors ON parent.id = ancestors.parent_id
        )
        SELECT 1 FROM ancestors WHERE id = NEW.id
    ) THEN
        RAISE EXCEPTION 'A taxonomy parent would close a cycle' USING ERRCODE = '23514';
    END IF;

    RETURN NEW;
END;
\$guard\$ LANGUAGE plpgsql
SQL, "DROP FUNCTION IF EXISTS \"{$function}\"()");

        $schema->object(
            SpaceSchema::TRIGGER,
            $trigger,
            $logical,
            "CREATE TRIGGER \"{$trigger}\" BEFORE INSERT OR UPDATE OF parent_id ON {$table} FOR EACH ROW EXECUTE FUNCTION \"{$function}\"()",
            "DROP TRIGGER IF EXISTS \"{$trigger}\" ON {$table}",
        );
    }

    public static function drop(SpaceSchema $schema, string $logical): void
    {
        if ($schema->driver() !== 'pgsql') {
            return;
        }

        $function = $schema->name($logical, 'cycle_guard');
        $trigger = $schema->name($logical, 'cycle_guard_trg');
        $schema->dropObject(SpaceSchema::TRIGGER, $trigger, $logical, "DROP TRIGGER IF EXISTS \"{$trigger}\" ON {$schema->wrapTable($logical)}");
        $schema->dropObject(SpaceSchema::FUNCTION, $function, $logical, "DROP FUNCTION IF EXISTS \"{$function}\"()");
    }
}
