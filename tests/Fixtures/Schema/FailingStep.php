<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;
use RuntimeException;

/**
 * Creates `broken`, then fails on the live connection before adding its second column while {@see self::$failing} is set. A transactional
 * database rolls the create back; MySQL and SQLite keep the half-built table.
 */
final class FailingStep implements SchemaStep
{
    public static bool $failing = false;

    public function up(SpaceSchema $schema): void
    {
        $schema->create('broken', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $table->string('first');
        });

        if (self::$failing) {
            // backfill() runs only against the live connection, never while the step is recorded for doctor/repair.
            $schema->backfill(static function (): never {
                throw new RuntimeException('step failed after create');
            });
        }

        $schema->alter('broken', static function (Blueprint $table): void {
            $table->string('second')->nullable();
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('broken');
    }
}
