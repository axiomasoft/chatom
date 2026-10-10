<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Exceptions\ChannelArchivedException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

final readonly class AuthorizeSender implements Stage
{
    public function __construct(
        private ChannelRepository $channels,
        private SenderAuthorization $authorization,
    ) {}

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);
        $member = $this->authorization->memberOf(
            channelId: $data->channelId,
            userId: resolve(ActorDirectory::class)->refOf($data->sender),
            space: $data->space,
        );

        if (! $member instanceof ChannelMember) {
            throw NotAMemberException::forMessage(
                "Sender [{$data->sender->getChatomId()}] is not a member of channel [{$data->channelId}].",
            );
        }

        // Archived channels are read-only. The reauthorize run checks the channel row
        // LockChannel holds, so a send cannot commit after a concurrent archive; the run
        // before the transaction reads the channel because an idempotent replay is answered
        // inside the transaction before reauthorization and must be refused too.
        $locked = $context->has(LockedSendChannel::class) ? $context->get(LockedSendChannel::class)->channel : null;
        $channel = $locked ?? $this->channels->find(id: $data->channelId, space: $data->space);
        $channelType = $context->channelType() ?? ($channel instanceof Channel ? $channel->type : 'messaging');

        if ($channel instanceof Channel && $channel->archived_at !== null) {
            throw ChannelArchivedException::forMessage("Chatom channel [{$data->channelId}] is archived.", ['channel_id' => $data->channelId]);
        }

        if ($this->authorization->isMuted($member)) {
            throw new MessageRejectedException(reason: 'muted');
        }

        if (! $this->authorization->allows(member: $member, action: ChannelAction::SendMessage, channelType: $channelType)) {
            throw new MessageRejectedException(reason: 'not_allowed');
        }
    }
}
