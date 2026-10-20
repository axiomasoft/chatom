<?php

declare(strict_types=1);

namespace Acme\Threads\Internal\Schema\Steps;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

/**
 * One node per message of a threaded channel. `path` is the concatenation of 20-digit zero-padded positions from the
 * top-level ancestor down to the message: digits only, so its byte order is the tree order on any collation; at most
 * nine segments (depth 8), hence 180 characters.
 */
final class V1_CreateThreadNodes implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('acme_thread_nodes', static function (Blueprint $table) use ($schema): void {
            $schema->reference($table, 'message_id');
            $table->primary('message_id');
            $schema->reference($table, 'root_id');
            $path = $table->string('path', 180);

            if ($schema->driver() === 'mysql') {
                // Digits only: a byte per character, ordered by bytes.
                $path->charset('ascii')->collation('ascii_bin');
            }
            $table->unsignedTinyInteger('depth');
            $schema->counter($table, 'reply_count', 0);
            $schema->time($table, 'last_reply_at');
            $schema->index($table, ['root_id', 'path'], 'root_path_idx');
            $schema->foreign($table, 'message_id', 'messages', 'message_id_fk');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('acme_thread_nodes');
    }
}
