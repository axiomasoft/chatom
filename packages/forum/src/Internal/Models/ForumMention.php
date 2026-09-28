<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Models;

use Chatom\Mentions\Models\Mention;
use Chatom\Spaces\Models\Concerns\HasChatomPanel;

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

    protected string $chatomEntity = 'mentions';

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
