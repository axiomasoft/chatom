<?php

declare(strict_types=1);

namespace Chatom\Mentions\Internal\Services;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Mentions\Contracts\Mentions;
use Chatom\Mentions\Data\ListMentions;
use Chatom\Mentions\Data\MentionView;
use Chatom\Mentions\Internal\Views\MentionViewMapper;
use Chatom\Mentions\Models\Mention;
use Chatom\Support\Data\Page;
use Chatom\Support\Internal\Views\PageMapper;

final readonly class MentionsApi implements Mentions
{
    public function __construct(
        private MentionService $mentions,
        private ActorDirectory $actors,
        private MentionViewMapper $views,
    ) {}

    public function list(ListMentions $query): Page
    {
        return PageMapper::fromCursor(
            $this->mentions->forActor(
                actor: $this->actors->resolve($query->actor),
                cursor: $query->cursor,
                limit: $query->limit,
                space: $query->space?->value,
            ),
            fn (Mention $mention): MentionView => $this->views->map($mention),
        );
    }
}
