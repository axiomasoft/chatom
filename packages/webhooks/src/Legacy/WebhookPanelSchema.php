<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Legacy;

use Chatom\Plugins\Legacy\PanelSchemaContributor;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelTransaction;
use Chatom\Webhooks\Internal\Schema\WebhookTables;

/** @internal Temporary seam; replaced by the plugin registrar. */
final readonly class WebhookPanelSchema implements PanelSchemaContributor
{
    public function __construct(private WebhookTables $tables) {}

    public function create(Panel $panel): void
    {
        $this->tables->create($panel);
    }

    public function drop(Panel $panel): void
    {
        $schema = PanelTransaction::schema($panel);
        $schema->dropIfExists($panel->table('webhook_deliveries'));
        $schema->dropIfExists($panel->table('webhook_endpoints'));
    }

    public function expectedTables(Panel $panel): array
    {
        return [$panel->table('webhook_endpoints'), $panel->table('webhook_deliveries')];
    }

    public function operationalIndexes(Panel $panel): array
    {
        return [];
    }

    public function createsEntity(string $entity): bool
    {
        return false;
    }

    public function createEntity(Panel $panel, string $entity): void {}

    public function dropEntity(Panel $panel, string $entity): void {}
}
