<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Models;

use Chatom\Members\Models\ChannelMember;
use Chatom\Spaces\Models\Concerns\HasChatomPanel;

/**
 * Per-panel member model for the forum panel (D13).
 *
 * A thin CONCRETE subclass: HasChatomPanel resolves getTable() to the forum
 * panel's "members" table (forum_members) and the panel's id strategy, so the
 * core repositories rehydrate forum membership rows to the isolated table — never
 * a runtime $table footgun.
 */
final class ForumMember extends ChannelMember
{
    use HasChatomPanel;

    protected string $chatomEntity = 'members';

    /**
     * Read the panel name from config('chatom-forum.panel') — the single source the provider
     * and side-table migrations also read — so renaming the forum panel re-points this
     * concrete model to the right {panel}_* table. 'default' fails fast in the provider.
     */
    protected function chatomPanelName(): string
    {
        return (string) config('chatom-forum.panel', 'forum');
    }
}
