<?php

declare(strict_types=1);

namespace Chatom\Enums\Channels;

enum ChannelTransitionCode: string
{
    case Created = 'created';
    case Unchanged = 'unchanged';
    case StaleRevision = 'stale_revision';
    case InvalidIntent = 'invalid_intent';
}
