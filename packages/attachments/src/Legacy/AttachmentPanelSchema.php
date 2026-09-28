<?php

declare(strict_types=1);

namespace Chatom\Attachments\Legacy;

use Chatom\Attachments\Internal\Schema\AttachmentTables;
use Chatom\Plugins\Legacy\PanelSchemaContributor;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelTransaction;

/** @internal Temporary seam; replaced by the plugin registrar. */
final readonly class AttachmentPanelSchema implements PanelSchemaContributor
{
    public function __construct(private AttachmentTables $tables) {}

    public function create(Panel $panel): void
    {
        if ($panel->featureEnabled('attachments')) {
            $this->tables->create($panel);
        }
    }

    public function drop(Panel $panel): void
    {
        PanelTransaction::schema($panel)->dropIfExists($panel->table('attachments'));
    }

    public function expectedTables(Panel $panel): array
    {
        return $panel->featureEnabled('attachments') ? [$panel->table('attachments')] : [];
    }

    public function operationalIndexes(Panel $panel): array
    {
        return [];
    }

    public function createsEntity(string $entity): bool
    {
        return $entity === 'attachments';
    }

    public function createEntity(Panel $panel, string $entity): void
    {
        $this->tables->create($panel);
    }

    public function dropEntity(Panel $panel, string $entity): void
    {
        $this->drop($panel);
    }
}
