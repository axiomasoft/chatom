<?php

declare(strict_types=1);

use Chatom\Messages\Internal\Actions\BackfillMessagePositions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * D20 channel position counter, message position/revision, and legacy backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        $space = $this->space();
        $channels = $space->table('channels');
        $messages = $space->table('messages');

        if (! Schema::hasColumn($channels, 'next_message_position')) {
            Schema::table($channels, function (Blueprint $blueprint): void {
                $blueprint->unsignedInteger('next_message_position')->default(0)->after('frozen');
            });
        }

        if (! Schema::hasColumn($messages, 'position')) {
            Schema::table($messages, function (Blueprint $blueprint): void {
                $blueprint->unsignedInteger('position')->nullable()->after('channel_id');
                $blueprint->string('position_source')->nullable()->after('position');
                $blueprint->unsignedInteger('revision')->default(1)->after('position_source');
            });
        }

        app(BackfillMessagePositions::class)->execute($space);

        Schema::table($messages, function (Blueprint $table) use ($messages): void {
            if (! $this->hasUnique($messages, ['channel_id', 'position'])) {
                $table->unique(['channel_id', 'position']);
            }

            if (! $this->hasIndex($messages, ['channel_id', 'position'])) {
                $table->index(['channel_id', 'position']);
            }
        });
    }

    public function down(): void
    {
        $space = $this->space();
        $channels = $space->table('channels');
        $messages = $space->table('messages');

        Schema::table($messages, function (Blueprint $table): void {
            $table->dropUnique(['channel_id', 'position']);
            $table->dropIndex(['channel_id', 'position']);
            $table->dropColumn(['position', 'position_source', 'revision']);
        });

        if (Schema::hasColumn($channels, 'next_message_position')) {
            Schema::table($channels, function (Blueprint $blueprint): void {
                $blueprint->dropColumn('next_message_position');
            });
        }
    }

    private function space(): Space
    {
        return app(SpaceRegistry::class)->default();
    }

    /**
     * @param  list<string>  $columns
     */
    private function hasUnique(string $table, array $columns): bool
    {
        $expected = $columns;
        sort($expected);

        foreach (Schema::getIndexes($table) as $index) {
            if (($index['unique'] ?? false) !== true) {
                continue;
            }

            $actual = $index['columns'];
            sort($actual);

            if ($actual === $expected) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $columns
     */
    private function hasIndex(string $table, array $columns): bool
    {
        $expected = $columns;
        sort($expected);

        foreach (Schema::getIndexes($table) as $index) {
            if (($index['unique'] ?? false) === true) {
                continue;
            }

            $actual = $index['columns'];
            sort($actual);

            if ($actual === $expected) {
                return true;
            }
        }

        return false;
    }
};
