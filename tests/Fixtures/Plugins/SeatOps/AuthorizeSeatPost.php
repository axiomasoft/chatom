<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\SeatOps;

use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use RuntimeException;

/** Authorize and Reauthorize of seat-ops.post: the actor needs SendMessage in the channel, decided by the Authorizer. */
final readonly class AuthorizeSeatPost implements Stage
{
    public function __construct(private Authorizer $authorizer, private SeatOpsChannels $channels) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        assert($command instanceof SeatPostCommand);

        // Reauthorize locks the channel row first (channel, then the seat the Authorizer reads in the decision frame).
        if ($context->phase() === Phase::Reauthorize && ! $this->channels->lock($context->connection(), $command->channel->value)) {
            throw new RuntimeException('The channel is gone.');
        }

        if (! $this->authorizer->can($context->actor(), ChannelAction::SendMessage, $command->channel, $context->space())) {
            throw new RuntimeException('Not allowed to post.');
        }
    }
}
