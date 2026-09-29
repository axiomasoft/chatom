<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Pipeline;

use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Documents\Internal\Data\NodeActionInput;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

final readonly class LockMessageChannel implements Stage
{
    public function __construct(private ChannelRepository $channels) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof NodeActionInput);
        $context->put(new LockedMessageChannel($this->channels->lockChannelForSend(channelId: $input->channelId, space: $input->space)));
    }
}
