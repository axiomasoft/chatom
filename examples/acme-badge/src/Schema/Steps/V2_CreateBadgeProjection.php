<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Schema\Steps;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;

final class V2_CreateBadgeProjection implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('badge_award_projection', static function (Blueprint $table) use ($schema): void {
            $schema->reference($table, 'message_id');
            $table->string('instance_id', 64);
            $table->string('title', 80);
            $table->primary(['message_id', 'instance_id']);
            $schema->foreign($table, 'message_id', 'messages', 'message_id_fk');
        });
        $source = $schema->table('badge_awards');
        $target = $schema->table('badge_award_projection');
        $schema->backfill(static function (Connection $database) use ($source, $target): void {
            $columns = ['message_id', 'instance_id', 'title'];
            $database->table($target)->insertUsing($columns, $database->table($source)->select($columns));
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('badge_award_projection');
    }
}
