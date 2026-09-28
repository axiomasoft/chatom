<?php

declare(strict_types=1);

use Chatom\Spaces\Panel;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * D14 membership.role CAS column for the default panel (P05.2).
 */
return new class extends Migration
{
    public function up(): void
    {
        $panel = $this->panel();
        $table = $panel->table('members');

        if (! Schema::hasColumn($table, 'revision')) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->unsignedInteger('revision')->default(1)->after('channel_role');
            });
        }
    }

    public function down(): void
    {
        $table = $this->panel()->table('members');

        if (Schema::hasColumn($table, 'revision')) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->dropColumn('revision');
            });
        }
    }

    private function panel(): Panel
    {
        return (new Panel)->id('default');
    }
};
