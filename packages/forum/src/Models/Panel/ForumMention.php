<?php

declare(strict_types=1);

namespace Chatom\Forum\Models\Panel;

use Chatom\Models\Concerns\HasChatomPanel;
use Chatom\Models\Mentions\Mention;

/**
 * Per-panel mention model for the forum panel (D13).
 *
 * A thin CONCRETE subclass: HasChatomPanel resolves getTable() to the forum
 * panel's "mentions" table (forum_mentions) and the panel's id strategy, so a
 * mention on a forum post lands in the isolated table — never a runtime $table
 * footgun.
 */
final class ForumMention extends Mention
{
    use HasChatomPanel;

    protected string $chatomPanel = 'forum';

    protected string $chatomEntity = 'mentions';
}
