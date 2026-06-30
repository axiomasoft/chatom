<?php

declare(strict_types=1);

namespace Chatom\Forum\Models\Panel;

use Chatom\Models\Concerns\HasChatomPanel;
use Chatom\Models\Reactions\Reaction;

/**
 * Per-panel reaction model for the forum panel (D13).
 *
 * A thin CONCRETE subclass: HasChatomPanel resolves getTable() to the forum
 * panel's "reactions" table (forum_reactions) and the panel's id strategy, so a
 * reaction on a forum post lands in the isolated table — never a runtime $table
 * footgun.
 */
final class ForumReaction extends Reaction
{
    use HasChatomPanel;

    protected string $chatomPanel = 'forum';

    protected string $chatomEntity = 'reactions';
}
