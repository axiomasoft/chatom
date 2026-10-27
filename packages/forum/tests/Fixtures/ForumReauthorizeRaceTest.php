<?php

declare(strict_types=1);

use Chatom\Forum\Tests\Support\PortInputs;
use Chatom\Forum\Votes\Internal\Data\CastVoteCommand;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

/** A test stage that runs the race step a test sets, inside the operation it is contributed to. */
final class RaceForumHook implements Stage
{
    public static ?Closure $work = null;

    public function handle(OperationContext $context): void
    {
        if (self::$work instanceof Closure) {
            (self::$work)();
        }
    }
}

/** A Validate stage of another plugin that swaps the forum command for a copy (the vote value flipped). */
final class ForumForeignRewriteStage implements Stage
{
    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        assert($command instanceof CastVoteCommand);
        $context->replaceCommand(new CastVoteCommand(PortInputs::message($command->message), PortInputs::channel($command->channel), $command->voter, -$command->value));
    }
}
