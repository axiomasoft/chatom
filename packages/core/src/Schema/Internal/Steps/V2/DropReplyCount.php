<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Steps\V2;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

final class DropReplyCount implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->alter('messages', static function (Blueprint $table): void {
            $table->dropColumn('reply_count');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->alter('messages', static function (Blueprint $table) use ($schema): void {
            $schema->counter($table, 'reply_count', 0);
        });
    }
}
