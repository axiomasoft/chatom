<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Closure;

/**
 * Pipe 3 — gate the send. Runs BEFORE PersistMessage and may reject:
 *   - not an active member of the channel  -> NotAMemberException
 *   - role not granted SendMessage by type -> MessageRejectedException
 *   - member muted                          -> MessageRejectedException
 *
 * Authorization rules live in SenderAuthorization (read-only evaluator), reused
 * by the ReactionService (Unit 9b). The reaction rule (BOTH the type flag AND the
 * AddReaction grant) is encoded there via canReact(); reactions are authorized in
 * that service, not on this send path.
 */
final readonly class AuthorizeSender implements MessagePipe
{
    public function __construct(
        private ChannelRepository $channels,
        private SenderAuthorization $authorization,
    ) {}

    public function handle(MessagePipeData $data, Closure $next): mixed
    {
        $data = SendMessageInput::fromPipe($data);
        $member = $this->authorization->memberOf(
            channelId: $data->channelId,
            userId: $data->sender->getChatomId(),
            space: $data->space,
        );

        if (! $member instanceof ChannelMember) {
            throw NotAMemberException::forMessage(
                "Sender [{$data->sender->getChatomId()}] is not a member of channel [{$data->channelId}].",
            );
        }

        $channel = $this->channels->find(id: $data->channelId, space: $data->space);
        $channelType = $channel instanceof Channel ? $channel->type : 'messaging';

        if ($this->authorization->isMuted($member)) {
            throw new MessageRejectedException(reason: 'muted');
        }

        if (! $this->authorization->allows(member: $member, action: ChannelAction::SendMessage, channelType: $channelType)) {
            throw new MessageRejectedException(reason: 'not_allowed');
        }

        return $next($data);
    }
}
