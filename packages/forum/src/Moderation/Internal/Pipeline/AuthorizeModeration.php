<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Pipeline;

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\Forum\Internal\Services\ForumActorGuard;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Moderation\Internal\Data\FlagPostCommand;
use Chatom\Forum\Moderation\Internal\Data\HidePostCommand;
use Chatom\Forum\Moderation\Internal\Data\ResolveFlagCommand;
use Chatom\Forum\Moderation\Internal\Data\RestorePostCommand;
use Chatom\Forum\Moderation\Internal\Services\ForumModerationAuthorization;
use Chatom\Messages\Contracts\MessageLookup;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use InvalidArgumentException;

/**
 * Authorize for forum.flag-post, forum.hide-post, forum.restore-post and forum.resolve-flag. Flagging asks for channel
 * membership only; hide, restore and resolve ask for membership plus the DeleteAnyMessage grant. A denied actor is a 403
 * and nothing is written. Runs again in Reauthorize on the locked channel row and seat (ForumActorGuard).
 */
final readonly class AuthorizeModeration implements Stage
{
    public function __construct(
        private ForumActorGuard $guard,
        private ForumModerationAuthorization $authorization,
        private MessageLookup $messages,
    ) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();

        match (true) {
            $command instanceof FlagPostCommand => $this->flag($context, $command),
            $command instanceof HidePostCommand => $this->moderate($context, $command->actor, $command->channel, $command->message),
            $command instanceof RestorePostCommand => $this->moderate($context, $command->actor, $command->channel, $command->message),
            $command instanceof ResolveFlagCommand => $this->moderate($context, $command->resolver, $command->channel, $this->flaggedPost($context, $command)),
            default => throw new InvalidArgumentException('Unexpected moderation command '.$command::class.'.'),
        };
    }

    private function flag(OperationContext $context, FlagPostCommand $command): void
    {
        $this->guard->assertOperation($context, $command->flagger);
        $this->guard->assertInChannel($context, $command->message, 'channel_id', $command->channel);
        $this->guard->assertAllowed($this->authorization->canFlag(channel: $command->channel, actor: $command->flagger, locked: $this->guard->locked($context)));
    }

    private function moderate(OperationContext $context, Actor $actor, Channel $channel, ?Message $message = null): void
    {
        $this->guard->assertOperation($context, $actor);

        if ($message instanceof Message) {
            $this->guard->assertInChannel($context, $message, 'channel_id', $channel);
        } else {
            $this->guard->assertInSpace($context, $channel);
        }
        $this->guard->assertAllowed($this->authorization->canModerate(channel: $channel, actor: $actor, locked: $this->guard->locked($context)));
    }

    /**
     * The post a flag reports, so a flag of another channel or space cannot be resolved under this channel's rights; a
     * flag whose post is gone matches no channel. Neither the flag's post nor a post's channel ever changes, so the
     * plain read stays valid in Reauthorize, where moderate() then locks the channel and the seat.
     */
    private function flaggedPost(OperationContext $context, ResolveFlagCommand $command): Message
    {
        $this->guard->assertInSpace($context, $command->flag);
        $post = $this->messages->find(id: StoredValue::string($command->flag->getAttribute('message_id')), space: $context->space()->value);
        $this->guard->assertAllowed($post instanceof Message);
        assert($post instanceof Message);

        return $post;
    }
}
