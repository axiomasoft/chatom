<?php

declare(strict_types=1);

namespace Chatom\Forum\Models\Panel;

use Chatom\Models\Concerns\HasChatomPanel;
use Chatom\Models\Members\ChannelMember;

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

    protected string $chatomPanel = 'forum';

    protected string $chatomEntity = 'members';
}
