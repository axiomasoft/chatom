<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

final class CreateMembers implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('members', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $schema->reference($table, 'channel_id');
            $schema->actor($table, 'user');
            $table->string('channel_role', 32);
            $schema->counter($table, 'revision', 1);
            $schema->time($table, 'joined_at', nullable: false);
            $schema->time($table, 'left_at');
            $schema->time($table, 'muted_until');
            $schema->reference($table, 'last_read_message_id', nullable: true);
            $schema->time($table, 'last_read_at');
            $schema->counter($table, 'last_read_position', default: null, nullable: true);
            $schema->counter($table, 'unread_count', 0);
            $table->boolean('notifications')->default(true);
            $schema->timestamps($table);

            $schema->unique($table, ['channel_id', 'user_type', 'user_id'], 'channel_user_unique');
            $schema->index($table, ['user_type', 'user_id', 'left_at'], 'user_left_at_idx');
            $schema->index($table, ['channel_id', 'id'], 'roster_idx');
            $schema->index($table, ['last_read_message_id'], 'last_read_message_id_idx');
            $schema->foreign($table, 'channel_id', 'channels', 'channel_id_fk');
            $schema->checkIn($table, 'channel_role', ['owner', 'moderator', 'member', 'guest']);
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('members');
    }
}
