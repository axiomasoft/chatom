<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Schema;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

final class CreateLifecycle implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('agentools_sources', static function (Blueprint $table) use ($schema): void {
            $table->string('source_key', 64);
            $table->primary(['source_key'], $schema->name('agentools_sources', 'primary'));
            $table->unsignedBigInteger('watermark');
            $table->boolean('admitted');
            $table->boolean('closed');
            $table->boolean('purged');
        });
        $schema->create('agentools_cleanup_receipts', static function (Blueprint $table) use ($schema): void {
            $table->string('dispatch_key', 64);
            $table->primary(['dispatch_key'], $schema->name('agentools_cleanup_receipts', 'primary'));
            $table->string('payload_hash', 64);
            $table->string('receipt_ref', 191);
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('agentools_cleanup_receipts');
        $schema->drop('agentools_sources');
    }
}
