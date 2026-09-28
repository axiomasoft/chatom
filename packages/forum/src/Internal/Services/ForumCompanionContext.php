<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Services;

use Chatom\Configuration\Exceptions\FrozenDefinitionException;
use Chatom\Forum\Exceptions\ForumPanelMisconfiguredException;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelRegistry;

/**
 * Forum sidecar tables are one physical set per connection, bound to the
 * configured forum panel (D23 DATA-PANEL). A second dedicated panel that claims
 * the same companion table name on that connection fails before a write.
 * Distinct connections may reuse the name.
 */
final class ForumCompanionContext
{
    public function __construct(private readonly ?PanelRegistry $registry = null) {}

    public function panel(): Panel
    {
        return ($this->registry ?? app(PanelRegistry::class))->get((string) config('chatom-forum.panel', 'forum'));
    }

    /**
     * @param  iterable<Panel>  $panels
     */
    public function assertSingleContext(iterable $panels, ?string $forumPanelId = null): void
    {
        $forumPanelId ??= (string) config('chatom-forum.panel', 'forum');
        $owners = [];

        foreach ($panels as $panel) {
            if ($panel->aliasOfId() !== null) {
                continue;
            }

            $ownsCompanion = $panel->getId() === $forumPanelId
                || $this->claimsCompanionTable($panel);

            if (! $ownsCompanion) {
                continue;
            }

            $key = $panel->connectionName().'|'.ForumTopic::TABLE;

            if (isset($owners[$key])) {
                throw ForumPanelMisconfiguredException::sharedCompanionTable(
                    panelId: $panel->getId(),
                    otherId: $owners[$key],
                    table: ForumTopic::TABLE,
                );
            }

            $owners[$key] = $panel->getId();
        }
    }

    private function claimsCompanionTable(Panel $panel): bool
    {
        try {
            return $panel->table('forum_topics') === ForumTopic::TABLE;
        } catch (FrozenDefinitionException) {
            return false;
        }
    }
}
