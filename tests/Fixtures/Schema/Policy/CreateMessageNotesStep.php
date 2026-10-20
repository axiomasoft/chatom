<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema\Policy;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

/** The companion shape: a 1:1 table keyed by the id of a `messages` row, with a cascading foreign key to it. */
final class CreateMessageNotesStep implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('message_notes', static function (Blueprint $table) use ($schema): void {
            $schema->reference($table, 'message_id');
            $table->primary('message_id');
            $table->string('note');
            $schema->foreign($table, 'message_id', 'messages', 'message_id_fk');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('message_notes');
    }
}
