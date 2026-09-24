<?php

declare(strict_types=1);

namespace Chatom\Forum\Models\Moderation\Concerns;

use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;

trait UsesForumPanel
{
    public function getConnectionName(): ?string
    {
        return $this->forumPanel()->connectionName();
    }

    protected function chatomIdStrategyKey(): string
    {
        return $this->forumPanel()->idStrategyKey();
    }

    private function forumPanel(): Panel
    {
        return app(PanelRegistry::class)->get((string) config('forum.panel', 'forum'));
    }
}
