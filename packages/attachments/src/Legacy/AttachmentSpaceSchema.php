<?php

declare(strict_types=1);

namespace Chatom\Attachments\Legacy;

use Chatom\Attachments\Internal\Schema\AttachmentTables;
use Chatom\Plugins\Legacy\SpaceSchemaContributor;
use Chatom\Spaces\Space;
use Chatom\Spaces\SpaceTransaction;

/** @internal Temporary seam; replaced by the plugin registrar. */
final readonly class AttachmentSpaceSchema implements SpaceSchemaContributor
{
    public function __construct(private AttachmentTables $tables) {}

    public function create(Space $space): void
    {
        if ($space->featureEnabled('attachments')) {
            $this->tables->create($space);
        }
    }

    public function drop(Space $space): void
    {
        SpaceTransaction::schema($space)->dropIfExists($space->table('attachments'));
    }

    public function expectedTables(Space $space): array
    {
        return $space->featureEnabled('attachments') ? [$space->table('attachments')] : [];
    }

    public function operationalIndexes(Space $space): array
    {
        return [];
    }

    public function createsEntity(string $entity): bool
    {
        return $entity === 'attachments';
    }

    public function createEntity(Space $space, string $entity): void
    {
        $this->tables->create($space);
    }

    public function dropEntity(Space $space, string $entity): void
    {
        $this->drop($space);
    }
}
