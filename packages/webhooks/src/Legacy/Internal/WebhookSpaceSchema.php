<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Legacy\Internal;

use Chatom\Plugins\Legacy\SpaceSchemaContributor;
use Chatom\Spaces\Space;
use Chatom\Webhooks\Internal\Schema\WebhookTables;
use Illuminate\Support\Facades\DB;

/** @internal Temporary seam; replaced by the plugin registrar. */
final readonly class WebhookSpaceSchema implements SpaceSchemaContributor
{
    public function __construct(private WebhookTables $tables) {}

    public function create(Space $space): void
    {
        $this->tables->create($space);
    }

    public function drop(Space $space): void
    {
        $schema = DB::connection($space->connectionName())->getSchemaBuilder();
        $schema->dropIfExists($space->table('webhook_deliveries'));
        $schema->dropIfExists($space->table('webhook_endpoints'));
    }

    public function expectedTables(Space $space): array
    {
        return [$space->table('webhook_endpoints'), $space->table('webhook_deliveries')];
    }

    public function operationalIndexes(Space $space): array
    {
        return [];
    }

    public function createsEntity(string $entity): bool
    {
        return false;
    }

    public function createEntity(Space $space, string $entity): void {}

    public function dropEntity(Space $space, string $entity): void {}
}
