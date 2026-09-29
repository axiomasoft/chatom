<?php

declare(strict_types=1);

namespace Chatom\Members\Internal\Pipeline;

use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Members\Internal\Data\MembershipInput;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

final readonly class LockMembership implements Stage
{
    public function __construct(private ChannelRepository $channels) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof MembershipInput);
        $context->put(new LockedMembership($this->channels->lockMembershipTransition(channelId: $input->channelId, userId: $input->member->getChatomId(), space: $input->space)));
    }
}
