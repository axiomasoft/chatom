<?php

declare(strict_types=1);

namespace Chatom\Forum\Models\Panel;

use Chatom\Models\Attachments\Attachment;
use Chatom\Models\Concerns\HasChatomPanel;

/**
 * Per-panel attachment model for the forum panel (D13).
 *
 * A thin CONCRETE subclass: HasChatomPanel resolves getTable() to the forum
 * panel's "attachments" table (forum_attachments) and the panel's id strategy, so
 * an attachment on a forum post lands in the isolated table — never a runtime
 * $table footgun.
 */
final class ForumAttachment extends Attachment
{
    use HasChatomPanel;

    protected string $chatomPanel = 'forum';

    protected string $chatomEntity = 'attachments';
}
