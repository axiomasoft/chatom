<?php

declare(strict_types=1);

use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P10.2 QRY-MEMBERSHIP: roster pages order by id after a channel_id lookup.
 * The unique (channel_id, user_id) key does not supply that order.
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = $this->space()->table('members');
        $index = $table.'_roster_idx';

        if (! Schema::hasTable($table) || $this->hasIndex($table, $index)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($index): void {
            $blueprint->index(['channel_id', 'id'], $index);
        });
    }

    public function down(): void
    {
        $table = $this->space()->table('members');
        $index = $table.'_roster_idx';

        if (! Schema::hasTable($table) || ! $this->hasIndex($table, $index)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($index): void {
            $blueprint->dropIndex($index);
        });
    }

    private function hasIndex(string $table, string $index): bool
    {
        foreach (Schema::getIndexes($table) as $row) {
            if (($row['name'] ?? '') === $index) {
                return true;
            }
        }

        return false;
    }

    private function space(): Space
    {
        return app(SpaceRegistry::class)->default();
    }
};
