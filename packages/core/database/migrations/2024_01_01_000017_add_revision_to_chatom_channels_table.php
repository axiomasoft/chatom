<?php

declare(strict_types=1);

use Chatom\Panels\Panel;
use Chatom\Support\PanelTransaction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        $panel = (new Panel)->id('default');
        $schema = PanelTransaction::schema($panel);
        $table = $panel->table('channels');

        if (! $schema->hasColumn($table, 'revision')) {
            $schema->table($table, static function (Blueprint $blueprint): void {
                $blueprint->unsignedInteger('revision')->default(1);
            });
        }
    }

    public function down(): void
    {
        $panel = (new Panel)->id('default');
        $schema = PanelTransaction::schema($panel);
        $table = $panel->table('channels');

        if ($schema->hasColumn($table, 'revision')) {
            $schema->table($table, static function (Blueprint $blueprint): void {
                $blueprint->dropColumn('revision');
            });
        }
    }
};
