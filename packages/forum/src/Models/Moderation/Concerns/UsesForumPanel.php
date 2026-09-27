<?php

declare(strict_types=1);

namespace Chatom\Forum\Models\Moderation\Concerns;

use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Chatom\Support\Config;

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
