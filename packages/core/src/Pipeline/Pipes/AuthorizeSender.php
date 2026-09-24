<?php

declare(strict_types=1);

namespace Chatom\Pipeline\Pipes;

use Chatom\Contracts\Channels\ChannelRepository;
use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Enums\ChannelTypes\ChannelAction;
use Chatom\Exceptions\Messages\MessageRejectedException;
use Chatom\Exceptions\NotAMemberException;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Services\ChannelTypes\SenderAuthorization;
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

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        $member = $this->authorization->memberOf(
            channelId: $data->channelId,
            userId: $data->sender->getChatomId(),
            panel: $data->panel,
        );

        if (! $member instanceof ChannelMember) {
            throw new NotAMemberException(
                "Sender [{$data->sender->getChatomId()}] is not a member of channel [{$data->channelId}].",
            );
        }

        $channel = $this->channels->find(id: $data->channelId, panel: $data->panel);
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
