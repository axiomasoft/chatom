<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

final class CreateMentions implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('mentions', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $schema->reference($table, 'message_id');
            $schema->actor($table, 'user');
            $schema->time($table, 'created_at');

            $schema->unique($table, ['message_id', 'user_type', 'user_id'], 'message_user_unique');
            $schema->index($table, ['user_type', 'user_id'], 'user_idx');
            $schema->foreign($table, 'message_id', 'messages', 'message_id_fk');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('mentions');
    }
}
