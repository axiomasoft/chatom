<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Documents\Internal\Data\NodeActionInput;
use Chatom\Members\Models\ChannelMember;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Support\Internal\Values;

final readonly class AuthorizeInteraction implements Stage
{
    public function __construct(private ChannelRepository $channels, private SenderAuthorization $authorization) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof NodeActionInput);
        $channel = $context->has(LockedMessageChannel::class) ? $context->get(LockedMessageChannel::class)->channel : $this->channels->find(id: $input->channelId, space: $input->space);

        if (! $channel instanceof Channel) {
            throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$input->channelId}].");
        }
        $member = $this->authorization->memberOf(channelId: $input->channelId, userId: resolve(ActorDirectory::class)->refOf($input->actor), space: $input->space);

        if (! $member instanceof ChannelMember || ! $this->authorization->canInteract(member: $member, channelType: Values::string($channel->getAttribute('type')))) {
            throw ActionNotAllowedException::forMessage("Actor [{$input->actor->getChatomId()}] may not interact with nodes in channel [{$input->channelId}].");
        }
    }
}
