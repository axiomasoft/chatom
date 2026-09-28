<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Models;

use Chatom\Channels\Models\Channel;
use Chatom\Spaces\Models\Concerns\HasChatomPanel;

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

    protected string $chatomEntity = 'channels';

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
