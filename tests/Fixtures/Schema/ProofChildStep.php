<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Schema;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

/** Creates `proof_child`: no key of its own, an ordinary index and a foreign key to `fixture` — the provable foreign-key shape. */
final class ProofChildStep implements SchemaStep
{
    public static bool $unknownModifier = false;

    public function up(SpaceSchema $schema): void
    {
        $schema->create('proof_child', static function (Blueprint $table) use ($schema): void {
            $schema->reference($table, 'fixture_id');
            $schema->index($table, ['fixture_id'], 'fixture_idx');
            $schema->foreign($table, 'fixture_id', 'fixture', 'fixture_fk');

            if (self::$unknownModifier) {
                foreach ($table->getCommands() as $command) {
                    if ($command->get('name') === 'foreign') {
                        $command->unknownModifier = true;
                    }
                }
            }
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->drop('proof_child');
    }
}
