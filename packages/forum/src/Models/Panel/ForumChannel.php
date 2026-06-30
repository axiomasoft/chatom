<?php

declare(strict_types=1);

namespace Chatom\Forum\Models\Panel;

use Chatom\Models\Channels\Channel;
use Chatom\Models\Concerns\HasChatomPanel;

/**
 * Per-panel channel model for the forum panel (D13).
 *
 * A thin CONCRETE subclass — never a runtime $table footgun: HasChatomPanel
 * resolves getTable() to the forum panel's "channels" table (forum_channels) and
 * uses the panel's id strategy, so queued jobs, broadcasts and Scout rehydrate to
 * the right table. The forum panel binds this model to the 'channel' entity key so
 * the core channel repository instantiates it for forum_* rows.
 */
final class ForumChannel extends Channel
{
    use HasChatomPanel;

    protected string $chatomPanel = 'forum';

    protected string $chatomEntity = 'channels';
}
