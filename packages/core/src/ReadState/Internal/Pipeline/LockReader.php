<?php

declare(strict_types=1);

namespace Chatom\ReadState\Internal\Pipeline;

use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\ReadState\Internal\Data\MarkReadInput;

final readonly class LockReader implements Stage
{
    public function __construct(private ChannelRepository $channels) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof MarkReadInput);
        $context->put(new LockedReader($this->channels->lockMemberForReadMark(channelId: $input->channelId, userId: $input->reader->getChatomId(), space: $input->space)));
    }
}
