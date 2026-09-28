<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Models;

use Chatom\Configuration\Config;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelRegistry;

trait UsesForumPanel
{
    public function getConnectionName(): ?string
    {
        return $this->forumPanel()?->connectionName() ?? parent::getConnectionName();
    }

    protected function chatomIdStrategyKey(): string
    {
        return $this->forumPanel()?->idStrategyKey() ?? Config::idStrategy();
    }

    private function forumPanel(): ?Panel
    {
        if (! app()->bound(PanelRegistry::class)) {
            return null;
        }

        $registry = app(PanelRegistry::class);
        $id = (string) config('chatom-forum.panel', 'forum');

        return $registry->has($id) ? $registry->get($id) : null;
    }
}
