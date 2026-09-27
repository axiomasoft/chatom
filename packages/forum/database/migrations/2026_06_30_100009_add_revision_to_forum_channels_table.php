<?php

declare(strict_types=1);

use Chatom\Panels\PanelRegistry;
use Chatom\Support\PanelTransaction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        $panel = app(PanelRegistry::class)->get((string) config('chatom-forum.panel', 'forum'));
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
        $panel = app(PanelRegistry::class)->get((string) config('chatom-forum.panel', 'forum'));
        $schema = PanelTransaction::schema($panel);
        $table = $panel->table('channels');

        if ($schema->hasColumn($table, 'revision')) {
            $schema->table($table, static function (Blueprint $blueprint): void {
                $blueprint->dropColumn('revision');
            });
        }
    }
};
