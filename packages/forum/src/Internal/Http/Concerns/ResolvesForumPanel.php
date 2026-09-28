<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Http\Concerns;

use Illuminate\Http\Request;

/**
 * Pins every forum controller to the forum's OWN chatom panel (config('chatom-forum.panel'),
 * default 'forum'). It overrides the base Controller::panel(), which otherwise reads
 * the panel selector off the request and falls back to null (= the DEFAULT panel) —
 * so without this the forum would create and read its channels/posts in the default
 * chatom_* tables instead of the isolated forum_* schema.
 *
 * The panel is NOT taken from the request here: the forum is a closed domain bound to
 * its panel by config (the SINGLE source the provider, the per-panel models and the
 * side-table migrations all read), so a client cannot pass ?panel=… to escape the
 * isolation. A host app may RENAME the forum's panel by overriding config('chatom-forum.panel')
 * to any dedicated name before the registry builds; it must NOT be 'default' — the forum
 * requires its own panel, and sharing the default messenger panel is unsupported in v1
 * (ForumPanelProvider throws ForumPanelMisconfiguredException fail-fast).
 */
trait ResolvesForumPanel
{
    /**
     * The forum panel name from config — never the request-carried selector.
     */
    protected function panel(Request $request): ?string
    {
        return (string) config('chatom-forum.panel', 'forum');
    }
}
