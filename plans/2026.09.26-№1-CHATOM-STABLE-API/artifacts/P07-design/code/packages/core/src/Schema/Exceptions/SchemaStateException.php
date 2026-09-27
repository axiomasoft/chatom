<?php

declare(strict_types=1);

namespace Chatom\Schema\Exceptions;

use Chatom\Attributes\Api;
use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;

/**
 * The database does not agree with the schema a migration expects. Never repaired automatically: every message names
 * the command that inspects (doctor) or records (repair) the state.
 */
#[Api(since: '1.0')]
final class SchemaStateException extends ChatomException
{
    public static function unknownSpace(string $space, string $migration): self
    {
        return self::conflict(
            "Migration [{$migration}] targets space [{$space}], which is not a compiled schema space (unknown or an alias). ".
            'Restore the space definition, or delete the generated migration files of that space.',
            ['space' => $space],
        );
    }

    public static function unknownStep(string $component, string $step): self
    {
        return self::conflict("Schema component [{$component}] has no step [{$step}]; the installed package is older than the migration.", [
            'component' => $component,
        ]);
    }

    public static function notApplicable(string $space, string $component): self
    {
        return self::conflict(
            "Schema component [{$component}] no longer applies to space [{$space}]. Run `php artisan chatom:schema:status` and remove the stale migration files.",
            ['space' => $space, 'component' => $component],
        );
    }

    public static function coreMissing(string $space): self
    {
        return self::conflict("Space [{$space}] has no space_state row: its core baseline is not migrated. Run `php artisan migrate` in order.", [
            'space' => $space,
        ]);
    }

    public static function objectsExist(string $space, string $component, string $step, string $tables): self
    {
        return self::conflict(
            "Step [{$component}/{$step}] of space [{$space}] would create [{$tables}], which already exist but the step is not in the migrations journal. ".
            "Inspect with `php artisan chatom:schema:doctor --space={$space}`; if the objects are complete, record the step with ".
            "`php artisan chatom:schema:repair --space={$space} --component={$component} --step={$step}`.",
            ['space' => $space, 'component' => $component],
        );
    }

    public static function drift(string $space, string $recorded, string $current): self
    {
        return new self(
            ErrorCode::SpaceDefinitionDrift->value,
            ErrorCode::SpaceDefinitionDrift->category(),
            "The storage definition of space [{$space}] changed after its first migrate (id strategy, table prefix or table map). ".
            'Restore the previous definition, or rename the database objects yourself and run '.
            "`php artisan chatom:schema:repair --space={$space} --accept-definition`.",
            ['space' => $space, 'recorded' => substr($recorded, 0, 12), 'current' => substr($current, 0, 12)],
        );
    }

    public static function repairRefused(string $reason): self
    {
        return new self(ErrorCode::RepairRefused->value, ErrorCode::RepairRefused->category(), $reason);
    }

    /** @param  array<string, scalar|null>  $context */
    private static function conflict(string $message, array $context): self
    {
        return new self(ErrorCode::SchemaConflict->value, ErrorCode::SchemaConflict->category(), $message, $context);
    }
}
