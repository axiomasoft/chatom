<?php

declare(strict_types=1);

use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * D20 private read mark: authoritative `last_read_position` per membership (P05.5).
 */
return new class extends Migration
{
    public function up(): void
    {
        $space = $this->space();
        $members = $space->table('members');
        $messages = $space->table('messages');

        if (! Schema::hasColumn($members, 'last_read_position')) {
            Schema::table($members, function (Blueprint $table): void {
                $table->unsignedInteger('last_read_position')->nullable()->after('last_read_at');
            });
        }

        if (Schema::hasColumn($members, 'last_read_message_id')) {
            $cursor = DB::table($members)
                ->whereNotNull('last_read_message_id')
                ->whereNull('last_read_position')
                ->get(['id', 'last_read_message_id']);

            foreach ($cursor as $row) {
                $position = DB::table($messages)
                    ->where('id', $row->last_read_message_id)
                    ->value('position');

                if ($position === null) {
                    continue;
                }

                DB::table($members)
                    ->where('id', $row->id)
                    ->update(['last_read_position' => (int) $position]);
            }
        }
    }

    public function down(): void
    {
        $table = $this->space()->table('members');

        if (Schema::hasColumn($table, 'last_read_position')) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->dropColumn('last_read_position');
            });
        }
    }

    private function space(): Space
    {
        return app(SpaceRegistry::class)->default();
    }
};
