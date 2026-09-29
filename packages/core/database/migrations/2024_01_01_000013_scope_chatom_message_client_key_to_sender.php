<?php

declare(strict_types=1);

use Chatom\Spaces\Internal\SpaceRegistry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Actor-aware message identity (OB-P01.3-SEND-KEY-SCOPE). Fresh installs already
 * create the three-column unique. This migration rewrites databases that still
 * have the channel-wide key. NULL client keys stay distinct, so an unkeyed send
 * is still a new message.
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = $this->messagesTable();

        if ($this->hasUnique($table, ['channel_id', 'sender_id', 'client_message_id'])) {
            return;
        }

        Schema::table($table, function (Blueprint $table): void {
            $table->dropUnique(['channel_id', 'client_message_id']);
            $table->unique(['channel_id', 'sender_id', 'client_message_id']);
        });
    }

    public function down(): void
    {
        $table = $this->messagesTable();

        if (! $this->hasUnique($table, ['channel_id', 'sender_id', 'client_message_id'])) {
            return;
        }

        Schema::table($table, function (Blueprint $table): void {
            $table->dropUnique(['channel_id', 'sender_id', 'client_message_id']);
            $table->unique(['channel_id', 'client_message_id']);
        });
    }

    private function messagesTable(): string
    {
        return app(SpaceRegistry::class)->default()->table('messages');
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
};
