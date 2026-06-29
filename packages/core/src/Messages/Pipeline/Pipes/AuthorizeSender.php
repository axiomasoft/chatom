<?php

declare(strict_types=1);

namespace Chatom\Messages\Pipeline\Pipes;

use Chatom\Channels\ChannelRepository;
use Chatom\ChannelTypes\Enums\ChannelAction;
use Chatom\ChannelTypes\SenderAuthorization;
use Chatom\Exceptions\MessageRejectedException;
use Chatom\Exceptions\NotAMemberException;
use Chatom\Messages\MessagePipe;
use Chatom\Messages\SendMessageData;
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

        if ($member === null) {
            throw new NotAMemberException(
                "Sender [{$data->sender->getChatomId()}] is not a member of channel [{$data->channelId}].",
            );
        }

        $channel = $this->channels->find(id: $data->channelId, panel: $data->panel);
        $channelType = $channel === null ? 'messaging' : $channel->type;

        if ($this->authorization->isMuted($member)) {
            throw new MessageRejectedException(reason: 'muted');
        }

        if (! $this->authorization->allows(member: $member, action: ChannelAction::SendMessage, channelType: $channelType)) {
            throw new MessageRejectedException(reason: 'not_allowed');
        }

        return $next($data);
    }
}
