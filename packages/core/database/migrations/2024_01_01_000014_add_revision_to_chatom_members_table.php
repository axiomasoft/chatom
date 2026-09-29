<?php

declare(strict_types=1);

use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * D14 membership.role CAS column for the default space (P05.2).
 */
return new class extends Migration
{
    public function up(): void
    {
        $space = $this->space();
        $table = $space->table('members');

        if (! Schema::hasColumn($table, 'revision')) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->unsignedInteger('revision')->default(1)->after('channel_role');
            });
        }
    }

    public function down(): void
    {
        $table = $this->space()->table('members');

        if (Schema::hasColumn($table, 'revision')) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->dropColumn('revision');
            });
        }
    }

    private function space(): Space
    {
        return app(SpaceRegistry::class)->default();
    }
};
