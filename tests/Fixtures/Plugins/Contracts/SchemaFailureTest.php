<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Contracts;

use Chatom\ChatomServiceProvider;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Testkit\Contracts\PluginContractTestCase;
use Illuminate\Database\Schema\Blueprint;

require_once __DIR__.'/Support.php';

class SchemaFailureTest extends PluginContractTestCase
{
    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, FixtureProvider::class];
    }

    protected function plugin(): string
    {
        return ValidPlugin::class;
    }

    protected function assertMigratedSchema(SchemaSpace $space): void
    {
        $this->app['db']->connection($space->connection)->getSchemaBuilder()->table($space->table('channels'), static function (Blueprint $table): void {
            $table->string('contract_unexpected');
        });
    }
}
