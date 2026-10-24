<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Source probe: schema create/alter/drop/rename of tables another package owns. Never executed. */
final class ForeignDdl
{
    public function run(): void
    {
        Schema::table('chatom_messages', static function (Blueprint $table): void {
            $table->string('x')->nullable();
        });
        Schema::dropIfExists('chatom_polls');
        Schema::rename('chatom_channels', 'chatom_channels_old');
        Schema::create('chatom_forum_extra', static function (Blueprint $table): void {
            $table->id();
        });
    }
}
