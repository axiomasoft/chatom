<?php

declare(strict_types=1);

use Chatom\Spaces\SpaceRegistry;
use Chatom\Spaces\SpaceTransaction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        $space = app(SpaceRegistry::class)->get((string) config('chatom-forum.space', 'forum'));
        $schema = SpaceTransaction::schema($space);
        $table = $space->table('channels');

        if (! $schema->hasColumn($table, 'revision')) {
            $schema->table($table, static function (Blueprint $blueprint): void {
                $blueprint->unsignedInteger('revision')->default(1);
            });
        }
    }

    public function down(): void
    {
        $space = app(SpaceRegistry::class)->get((string) config('chatom-forum.space', 'forum'));
        $schema = SpaceTransaction::schema($space);
        $table = $space->table('channels');

        if ($schema->hasColumn($table, 'revision')) {
            $schema->table($table, static function (Blueprint $blueprint): void {
                $blueprint->dropColumn('revision');
            });
        }
    }
};
