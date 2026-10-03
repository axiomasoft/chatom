<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Schema\Steps;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

/** Immutable example schema: awards belong to their message and disappear on purge. */
final class V1_CreateBadgeAwards implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('badge_awards', static function (Blueprint $table) use ($schema): void {
            $schema->reference($table, 'message_id');
            $table->string('instance_id', 64);
            $table->string('title', 80);
            $schema->time($table, 'awarded_at', nullable: false);
            $table->primary(['message_id', 'instance_id']);
            $schema->foreign($table, 'message_id', 'messages', 'message_id_fk');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('badge_awards');
    }
}
