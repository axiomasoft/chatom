<?php

declare(strict_types=1);

namespace Chatom\Poll\Internal\Schema\Steps\V1;

use Illuminate\Database\Schema\Blueprint;

/** N6: a module schema step alters a table core owns. */
final class InjectedAlterCore
{
    public function up(object $schema): void
    {
        $schema->table('messages', static function (Blueprint $table): void {
            $table->string('poll_flag')->nullable();
        });
    }
}
