<?php

declare(strict_types=1);

namespace Acme\EchoBot\Schema\Steps;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

final readonly class V1_CreateBots implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('bots', static function (Blueprint $table): void {
            $table->unsignedBigInteger('id');
            $table->primary(['id']);
            $table->string('name');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('bots');
    }
}
