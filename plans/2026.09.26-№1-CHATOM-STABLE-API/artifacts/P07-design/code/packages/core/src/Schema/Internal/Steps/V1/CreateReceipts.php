<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Steps\V1;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

/**
 * Idempotency receipts. The receipt store recognises a duplicate by the violated constraint's name, which is
 * SpaceSchema::name('receipts', 'receipt_key') — the store derives it the same way. Key size stays under MySQL's
 * 3072-byte limit with utf8mb4: (32 + 64 + 64 + 255 + 255) × 4 = 2680 bytes.
 */
final class CreateReceipts implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('receipts', static function (Blueprint $table) use ($schema): void {
            $schema->actor($table, 'actor');
            $table->string('operation', 64);
            $table->string('target_key');
            $table->string('client_key');
            $table->unsignedTinyInteger('fingerprint_version');
            $table->char('fingerprint', 64);
            $table->string('state', 16);
            $table->string('outcome', 16)->nullable();
            $table->string('resource_type', 64)->nullable();
            $table->string('resource_id', 64)->nullable();
            $table->string('delivery_intent_id', 64)->nullable();
            $table->string('retention', 24);
            $schema->counter($table, 'attempt', default: null);
            $schema->timestamps($table);

            $schema->unique($table, ['actor_type', 'actor_id', 'operation', 'target_key', 'client_key'], 'receipt_key');
            $schema->checkIn($table, 'state', ['in_flight', 'committed', 'rolled_back']);
            $schema->checkIn($table, 'outcome', ['created', 'unchanged']);
            $schema->checkIn($table, 'retention', ['active', 'resource_deleted', 'resource_purged']);
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('receipts');
    }
}
