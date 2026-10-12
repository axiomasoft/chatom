<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Authorization\Policies\ChannelPolicy;
use Chatom\Channels\Models\Channel;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

/** A test stage that runs a closure against the live operation context (facts included). */
final class ForumContextHook implements Stage
{
    public static ?Closure $work = null;

    public function handle(OperationContext $context): void
    {
        if (self::$work instanceof Closure) {
            (self::$work)($context);
        }
    }
}

/** A space channel policy that hides every channel, members included. */
final readonly class ForumDenyViewChannelPolicy extends ChannelPolicy
{
    public function view(Actor $actor, Channel $channel): bool
    {
        return false;
    }
}
