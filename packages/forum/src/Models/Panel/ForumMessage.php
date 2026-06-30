<?php

declare(strict_types=1);

namespace Chatom\Forum\Models\Panel;

use Chatom\Models\Concerns\HasChatomPanel;
use Chatom\Models\Messages\Message;

/**
 * Per-panel message model for the forum panel (D13).
 *
 * A thin CONCRETE subclass: HasChatomPanel resolves getTable() to the forum
 * panel's "messages" table (forum_messages) and the panel's id strategy, so a
 * forum post rehydrates to the isolated table across jobs/broadcasts/Scout —
 * never a runtime $table footgun.
 */
final class ForumMessage extends Message
{
    use HasChatomPanel;

    protected string $chatomPanel = 'forum';

    protected string $chatomEntity = 'messages';
}
