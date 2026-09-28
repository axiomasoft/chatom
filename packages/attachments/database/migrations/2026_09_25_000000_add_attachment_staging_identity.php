<?php

declare(strict_types=1);

use Chatom\Attachments\Internal\Schema\AttachmentStagingSchema;
use Chatom\Spaces\PanelRegistry;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $schema = new AttachmentStagingSchema;

        foreach (app(PanelRegistry::class)->all() as $panel) {
            $schema->apply($panel);
        }
    }

    public function down(): void
    {
        // Forward-only: old rows and in-flight uploads may depend on these columns.
    }
};
