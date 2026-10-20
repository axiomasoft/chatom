<?php

declare(strict_types=1);

namespace Acme\Board\Internal\Schema\Steps;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

/** A topic that is discussed through the threads package: its channel must be a bound subject there. */
final class V1_CreateBoardTopicThreads implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('acme_board_topic_threads', static function (Blueprint $table) use ($schema): void {
            $schema->reference($table, 'channel_id');
            $table->primary('channel_id');
            $schema->time($table, 'opened_at');
            $schema->foreign($table, 'channel_id', 'acme_thread_subjects', 'subject_fk', references: 'channel_id');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('acme_board_topic_threads');
    }
}
