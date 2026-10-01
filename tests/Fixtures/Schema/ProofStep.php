<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

/**
 * Creates `proof`: only shapes the catalog proof attests on PostgreSQL 17 and MySQL 8.4 (DA-03) — no primary key, unique
 * index or CHECK, whose modifiers or expression text are still unverified — so doctor and repair can prove it.
 */
final class ProofStep implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->create('proof', static function (Blueprint $table) use ($schema): void {
            $table->string('label', 32);
            $table->integer('amount');
            $table->boolean('active');
            $table->text('note')->nullable();
            $schema->index($table, ['label'], 'label_idx');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('proof');
    }
}
