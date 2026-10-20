<?php

declare(strict_types=1);

namespace Acme\Board\Internal\Schema\Steps;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

/** One row per topic: the board's own data about a channel it created. */
final class V1_CreateBoardTopics implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('acme_board_topics', static function (Blueprint $table) use ($schema): void {
            $schema->reference($table, 'channel_id');
            $table->primary('channel_id');
            $table->string('title', 255);
            $schema->foreign($table, 'channel_id', 'channels', 'channel_id_fk');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('acme_board_topics');
    }
}
