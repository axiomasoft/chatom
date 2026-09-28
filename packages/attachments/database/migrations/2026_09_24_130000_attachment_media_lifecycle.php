<?php

declare(strict_types=1);

use Chatom\Attachments\Internal\Schema\AttachmentLifecycleSchema;
use Chatom\Spaces\Space;
use Illuminate\Database\Migrations\Migration;

/**
 * Media lifecycle columns for attachments already created by the published
 * 2024_01_01_000005 migration. Does not edit that file.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new AttachmentLifecycleSchema)->apply(space: $this->space());
    }

    public function down(): void
    {
        // Forward-only. Dropping the columns would strand staged rows.
    }

    private function space(): Space
    {
        return (new Space)->id('default');
    }
};
