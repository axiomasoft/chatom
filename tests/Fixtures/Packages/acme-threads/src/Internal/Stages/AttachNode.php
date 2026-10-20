<?php

declare(strict_types=1);

namespace Acme\Threads\Internal\Stages;

use Acme\Threads\Internal\Persistence\ThreadNodes;
use Acme\Threads\Internal\Settings\ThreadsSettings;
use Chatom\Messages\Pipeline\SentMessage;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Illuminate\Database\DatabaseManager;

/**
 * Writes the node of the stored message in the transaction of the send: a rolled-back send leaves no node, and a replayed
 * send (which skips Project) cannot write a second one.
 */
final readonly class AttachNode implements Stage
{
    public function __construct(
        private ThreadsSettings $settings,
        private SpaceDefinitions $spaces,
        private DatabaseManager $database,
        private ThreadNodes $nodes,
    ) {}

    public function handle(OperationContext $context): void
    {
        if (! in_array($context->channelType(), $this->settings->channelTypes, true)) {
            return;
        }
        // The message is the model the Persist stage stored; a stage reads its attributes and never saves it.
        $message = $context->get(SentMessage::class)->message;

        $this->nodes->ensure(
            $this->spaces->get($context->space()),
            $this->database->connection($context->connection()),
            (string) $message->getKey(),
            (object) ['id' => $message->getKey(), 'parent_id' => $message->parent_id, 'position' => $message->position],
        );
    }
}
