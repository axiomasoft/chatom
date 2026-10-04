<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline\Stages;

use Chatom\Operations\Internal\Pipeline\Facts\OutboxIntents;
use Chatom\Operations\Internal\Pipeline\Facts\PendingProjections;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Outbox\Internal\Data\OutboundIntent;
use Chatom\Spaces\Contracts\SpaceDefinitions;

/**
 * core.record-outbox (Record, Db): writes every collected intent into the space outbox in the operation's
 * transaction. Outbox consumers run when the intent is staged, as before (D-P02-08).
 */
final readonly class RecordOutboxIntents implements Stage
{
    public function __construct(private SpaceDefinitions $spaces) {}

    public function handle(OperationContext $context): void
    {
        if ($context->has(PendingProjections::class)) {
            $context->get(PendingProjections::class)->publish($context);
        }

        if (! $context->has(OutboxIntents::class)) {
            return;
        }

        $space = $this->spaces->get($context->space());

        foreach ($context->get(OutboxIntents::class)->all() as $intent) {
            OutboundIntent::stage(
                space: $space,
                event: $intent['event'],
                eventId: $intent['eventId'],
                payload: [...$intent['payload'], '__actor' => get_object_vars($context->actor()), '__time' => now()->toISOString()],
                topic: $intent['topic'],
                resourceRevision: $intent['resourceRevision'],
                channelPosition: $intent['channelPosition'],
            );
        }
    }
}
