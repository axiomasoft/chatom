<?php

declare(strict_types=1);

namespace Chatom\Schema\Migrations;

use Chatom\Attributes\Api;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Illuminate\Container\Container;
use Illuminate\Database\Migrations\Migration;

/**
 * Base of every generated chatom migration: one (space × component × step). The file only names them; the schema lives
 * in the step class, and the migrator runs it on the space connection (in a transaction on PostgreSQL).
 *
 *     return new class extends StepMigration
 *     {
 *         protected string $space = 'crm';
 *         protected string $component = 'core';
 *         protected string $step = '2026_10_01_000002_create_channels';
 *     };
 */
#[Api(since: '1.0')]
abstract class StepMigration extends Migration
{
    protected string $space = '';

    protected string $component = '';

    protected string $step = '';

    public function getConnection(): ?string
    {
        return self::runner()->connectionFor($this->space);
    }

    public function up(): void
    {
        self::runner()->up($this->space, $this->component, $this->step);
    }

    public function down(): void
    {
        self::runner()->down($this->space, $this->component, $this->step);
    }

    private static function runner(): SchemaStepRunner
    {
        return Container::getInstance()->make(SchemaStepRunner::class);
    }
}
