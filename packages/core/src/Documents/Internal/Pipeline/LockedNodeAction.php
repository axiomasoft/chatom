<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Pipeline;

use Chatom\Authorization\Data\LockedChannel;
use Chatom\Messages\Data\LockedMessage;

final readonly class LockedNodeAction
{
    public function __construct(public LockedChannel $channel, public LockedMessage $message, public OwnedActionNode $node) {}
}
