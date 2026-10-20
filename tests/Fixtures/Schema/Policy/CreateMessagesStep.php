<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema\Policy;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

/** The core-like `messages` table that companion fixtures extend. */
final class CreateMessagesStep implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('messages', static function (Blueprint $table) use ($schema): void {
            $schema->key($table);
            $table->string('body');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('messages');
    }
}
