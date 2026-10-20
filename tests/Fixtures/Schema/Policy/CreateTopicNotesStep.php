<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema\Policy;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

/** A table of its own with a foreign key to `topics`; valid only when the component's dependsOn() names the owner of `topics`. */
final class CreateTopicNotesStep implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('topic_notes', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $schema->reference($table, 'topic_id');
            $schema->index($table, ['topic_id'], 'topic_idx');
            $schema->foreign($table, 'topic_id', 'topics', 'topic_id_fk');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('topic_notes');
    }
}
