<?php

declare(strict_types=1);

namespace Acme\Threads\Internal\Schema\Steps;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

/** The channel is the discussion of one host object; the pair (type, id) names that object and is unique. */
final class V1_CreateThreadSubjects implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('acme_thread_subjects', static function (Blueprint $table) use ($schema): void {
            $schema->reference($table, 'channel_id');
            $table->primary('channel_id');
            $type = $table->string('subject_type', 64);
            $id = $table->string('subject_id', 64);

            if ($schema->driver() === 'mysql') {
                // A subject is matched exactly: case, accents and trailing spaces stay significant.
                $type->collation('utf8mb4_0900_bin');
                $id->collation('utf8mb4_0900_bin');
            }
            $schema->unique($table, ['subject_type', 'subject_id'], 'subject_unique');
            $schema->foreign($table, 'channel_id', 'channels', 'channel_id_fk');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('acme_thread_subjects');
    }
}
