<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Http\Concerns;

use Chatom\Forum\Internal\Settings\ForumSettings;
use Illuminate\Http\Request;

/**
 * Pins every forum controller to the forum's OWN chatom space (config('chatom-forum.space'),
 * default 'forum'). It overrides the base Controller::space(), which otherwise reads
 * the space selector off the request and falls back to null (= the DEFAULT space) —
 * so without this the forum would create and read its channels/posts in the default
 * chatom_* tables instead of the isolated forum_* schema.
 *
 * The space is NOT taken from the request here: the forum is a closed domain bound to
 * its space by config (the SINGLE source the provider, the per-space models and the
 * side-table migrations all read), so a client cannot pass ?space=… to escape the
 * isolation. A host app may RENAME the forum's space by overriding config('chatom-forum.space')
 * to any dedicated name before the registry builds; it must NOT be 'default' — the forum
 * requires its own space, and sharing the default messenger space is unsupported in v1
 * (ForumSpaceProvider throws ForumSpaceMisconfiguredException fail-fast).
 */
trait ResolvesForumSpace
{
    /**
     * The forum space name from config — never the request-carried selector.
     */
    protected function space(Request $request): ?string
    {
        return resolve(ForumSettings::class)->space;
    }
}
