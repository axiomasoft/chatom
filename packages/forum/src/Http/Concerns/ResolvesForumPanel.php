<?php

declare(strict_types=1);

namespace Chatom\Forum\Http\Concerns;

use Illuminate\Http\Request;

/**
 * Pins every forum controller to the forum's OWN chatom panel (config('forum.panel'),
 * default 'forum'). It overrides the base Controller::panel(), which otherwise reads
 * the panel selector off the request and falls back to null (= the DEFAULT panel) —
 * so without this the forum would create and read its channels/posts in the default
 * chatom_* tables instead of the isolated forum_* schema.
 *
 * The panel is NOT taken from the request here: the forum is a closed domain bound to
 * its panel by config (the SINGLE source), so a client cannot pass ?panel=… to escape
 * the isolation. A host app re-points the whole forum by overriding config('forum.panel')
 * (the documented escape hatch); when set to 'default' the forum runs on the default
 * panel and still works.
 */
trait ResolvesForumPanel
{
    /**
     * The forum panel name from config — never the request-carried selector.
     */
    protected function panel(Request $request): ?string
    {
        return (string) config('forum.panel', 'forum');
    }
}
