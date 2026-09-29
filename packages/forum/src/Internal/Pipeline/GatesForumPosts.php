<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Pipeline;

use Chatom\Documents\Data\MessageDocument;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Enums\MessageType;

/**
 * Shared guards for the forum pre-publish pipeline gates. The gate pipes are appended
 * to the forum_topic channel type's extra_pipes, so they run for every send on that
 * type — but a gate must still EARLY-RETURN for anything it should not touch, so it
 * never changes behaviour outside its remit.
 *
 * A gate acts on a send ONLY when it is a regular post on the FORUM space. A send on
 * any other space (chat), or a non-regular (system/ephemeral/deleted) message, passes
 * straight through untouched — the config-honesty guarantee that the forum gates never
 * affect chat.
 */
trait GatesForumPosts
{
    /**
     * Whether this send is a gate-relevant forum post: a regular message on the
     * configured forum space. Everything else (chat spaces, system messages) is out of
     * scope and the gate passes it through.
     */
    protected function gatesThisSend(MessagePipeData $data): bool
    {
        if ($data->type() !== MessageType::Regular) {
            return false;
        }

        return $data->space() === $this->forumSpace();
    }

    /**
     * The canonical document of the send: the caller's content, or the plaintext body
     * wrapped into a single-paragraph doc (the same back-compat wrap the core pipeline
     * applies), so a gate can inspect a document regardless of how the caller sent it.
     */
    protected function documentOf(MessagePipeData $data): MessageDocument
    {
        return $data->content() ?? MessageDocument::fromPlainText($data->body());
    }

    /**
     * The configured forum space name — the single source every forum reference reads.
     */
    protected function forumSpace(): string
    {
        return app(ForumSettings::class)->space;
    }
}
