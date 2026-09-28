<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Schema;

use Chatom\Spaces\Panel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Add durable upload ownership and driver identity to populated panel tables. */
final class AttachmentStagingSchema
{
    public function apply(Panel $panel): void
    {
        $schema = Schema::connection($panel->connectionName());
        $table = $panel->table('attachments');

        if (! $schema->hasTable($table)) {
            return;
        }

        $present = collect($schema->getColumns($table))->keyBy('name');

        $schema->table($table, function (Blueprint $blueprint) use ($present): void {
            if (! $present->has('storage_driver')) {
                $blueprint->string('storage_driver')->nullable();
            }

            if (! $present->has('channel_id')) {
                $blueprint->string('channel_id')->nullable();
            }
        });
    }
}
