<?php

declare(strict_types=1);

namespace Acme\Threads\Internal\Stages;

use Acme\Threads\Contracts\ThreadTree;
use Acme\Threads\Internal\Persistence\ThreadNodes;
use Acme\Threads\Internal\Settings\ThreadsSettings;
use Acme\Threads\ThreadsRejection;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use LogicException;

/** A reply may sit at most MAX_DEPTH levels below its top-level message; the parent is read before anything is stored. */
final readonly class ValidateDepth implements Stage
{
    public function __construct(private ThreadsSettings $settings, private ThreadTree $tree) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();

        if (! $command instanceof MessagePipeData) {
            throw new LogicException('acme-threads.validate-depth requires message.send data.');
        }
        $parentId = $command->parentId();

        if ($parentId === null || ! in_array($context->channelType(), $this->settings->channelTypes, true)) {
            return;
        }
        $parentDepth = $this->tree->depthOf($context->space(), $parentId);

        if ($parentDepth !== null && $parentDepth >= ThreadNodes::MAX_DEPTH) {
            throw new MessageRejectedException(reason: ThreadsRejection::DepthExceeded);
        }
    }
}
