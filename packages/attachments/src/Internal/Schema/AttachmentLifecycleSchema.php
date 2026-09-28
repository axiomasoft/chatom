<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Schema;

use Chatom\Spaces\Panel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Forward media-lifecycle columns for an existing attachments table.
 * Fresh installs already receive them from PanelTablesBuilder.
 */
final class AttachmentLifecycleSchema
{
    public function apply(Panel $panel): void
    {
        $table = $panel->table('attachments');
        $schema = Schema::connection($panel->connectionName());

        if (! $schema->hasTable($table)) {
            return;
        }

        $present = collect($schema->getColumns($table))->keyBy('name');

        $schema->table($table, function (Blueprint $blueprint) use ($present): void {
            if (! $present->has('state')) {
                $blueprint->string('state')->default('finalized');
            }

            if (! $present->has('storage_key')) {
                $blueprint->string('storage_key')->nullable();
            }

            if (! $present->has('actor_namespace')) {
                $blueprint->string('actor_namespace')->nullable();
            }

            if (! $present->has('actor_id')) {
                $blueprint->string('actor_id')->nullable();
            }
        });

    }
}
