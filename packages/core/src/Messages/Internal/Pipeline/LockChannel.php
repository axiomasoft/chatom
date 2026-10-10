<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Channels\Exceptions\ChannelArchivedException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

/**
 * Locks the channel row for the send and refuses an archived channel. The check
 * runs under the lock, so a send cannot slip in after a concurrent archive commits.
 */
final readonly class LockChannel implements Stage
{
    public function __construct(private ChannelRepository $channels) {}

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);
        $channel = $this->channels->lockChannelForSend(channelId: $data->channelId, space: $context->space()->value);

        if ($channel->archived_at !== null) {
            throw ChannelArchivedException::forMessage("Chatom channel [{$data->channelId}] is archived.", ['channel_id' => $data->channelId]);
        }
    }
}
