<?php

declare(strict_types=1);

use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\StorageSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds two nullable, additive columns to the default-space channels table:
 *   - title      a human display heading distinct from the slug-ish `name`
 *                (a forum topic carries a title; ordinary channels leave it null)
 *   - locked_at  a moderation tombstone: when set the channel is locked (e.g. a
 *                closed forum topic), null while open. A timestamp, not a flag, so
 *                the moment of locking is recorded alongside the state.
 *
 * Both are nullable with no default, so every existing row stays valid and send
 * behaviour is unchanged until a consumer (axiomasoft/chatom-forum) populates them. The table
 * name resolves through the Channel model (chatom.table_names.channels), never a
 * hardcoded string.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->string('title')->nullable()->after('name');
            $table->timestamp('locked_at')->nullable()->after('archived_at');
        });
    }

    public function down(): void
    {
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->dropColumn(['title', 'locked_at']);
        });
    }

    private function table(): string
    {
        $model = app(StorageSettings::class)->model('channel');
        assert(is_a($model, Channel::class, true));

        return (new $model)->getTable();
    }
};
