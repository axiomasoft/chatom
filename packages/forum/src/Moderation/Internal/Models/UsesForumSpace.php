<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Models;

use Chatom\Configuration\Config;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;

trait UsesForumSpace
{
    public function getConnectionName(): ?string
    {
        return $this->forumSpace()?->connectionName() ?? parent::getConnectionName();
    }

    protected function chatomIdStrategyKey(): string
    {
        return $this->forumSpace()?->idStrategyKey() ?? Config::idStrategy();
    }

    private function forumSpace(): ?Space
    {
        if (! app()->bound(SpaceDefinitions::class)) {
            return null;
        }

        $registry = app(SpaceDefinitions::class);
        $id = (string) config('chatom-forum.space', 'forum');

        return $registry->has(SpaceId::from($id)) ? $registry->get(SpaceId::from($id)) : null;
    }
}
