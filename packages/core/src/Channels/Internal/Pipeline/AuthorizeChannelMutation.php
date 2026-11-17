<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Pipeline;

use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Authorization\Internal\Policies\SpacePolicyResolver;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Internal\Data\ChannelTransitionInput;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

#[Internal]
final readonly class AuthorizeChannelMutation implements Stage
{
    public function __construct(private ChannelRepository $channels, private SpacePolicyResolver $policies) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof ChannelTransitionInput);
        $channel = $context->has(LockedChannelTransition::class) ? $context->get(LockedChannelTransition::class)->channel : $this->channels->findIncludingTrashed(id: $input->channelId, space: $input->space);

        if ($channel === null) {
            throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$input->channelId}].");
        }
        $verb = substr($context->operation(), strlen('channel.'));
        $policy = $this->policies->forChannel($channel);
        $allowed = $verb === 'update' ? $policy->update($input->actor, $channel) : $policy->delete($input->actor, $channel);

        if (! $allowed) {
            throw ActionNotAllowedException::forMessage("Actor may not {$verb} channel [{$input->channelId}].");
        }
    }
}
