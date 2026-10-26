<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Operations\Internal\OperationHandles;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

final readonly class LockChannel implements Stage
{
    public function __construct(private ChannelRepository $channels) {}

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);
        $handle = resolve(ChannelAccess::class)->lock($context, ChannelId::from($data->channelId));
        $context->put($handle);
        $context->put(new LockedSendChannel(resolve(OperationHandles::class)->channel($context, $handle)['row']));
    }
}
