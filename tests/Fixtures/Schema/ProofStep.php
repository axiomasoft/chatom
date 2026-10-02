<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

/**
 * Creates `proof`: only shapes the catalog proof attests on PostgreSQL 17 and MySQL 8.4 (DA-03) — no primary key or unique index (modifiers
 * still unverified) and only a CHECK whose expression text has a proven normalization — so doctor and repair can prove it.
 */
final class ProofStep implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('proof', static function (Blueprint $table) use ($schema): void {
            $table->string('label', 32);
            $table->integer('amount');
            $table->unsignedInteger('quota');
            $table->boolean('active');
            $table->text('note')->nullable();
            $table->decimal('price', 8, 2)->unsigned();
            $table->dateTime('seen_at', 3)->nullable();
            $schema->index($table, ['label'], 'label_idx');
            $schema->check($table, 'amount_check', 'amount >= 0');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('proof');
    }
}
