<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Stages;

use AgenTools\Chatom\Bridge\BridgeAccess;
use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Contracts\OwnerDeliveryGate;
use AgenTools\Chatom\Data\DeliveryAttempt;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

final readonly class AuthorizeDelivery implements Stage
{
    public function __construct(private OwnerDeliveryGate $owner, private BridgeAccess $access) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();

        if (! $command instanceof MessagePipeData) {
            return;
        }
        $attempts = $command->contributions()[DeliveryAttempt::KEY] ?? [];

        if ($attempts === []) {
            return;
        }
        $attempt = $attempts[0];

        if (count($attempts) !== 1 || ! $attempt instanceof DeliveryAttempt
            || $attempt->intent->space->value !== $context->space()->value
            || $attempt->intent->destination->value !== $command->channelId()
            || $attempt->intent->response->assistant !== $context->actor()->id
            || $attempt->intent->content->toArray() !== $command->content()?->toArray()) {
            throw new BridgeFailure('DELIVERY_BINDING_INVALID');
        }
        $intent = $attempt->intent;
        $this->owner->assertCurrent($intent, $attempt->fence);
        $this->access->assertSource($intent->tenant, $intent->input->origin, $intent->space, $intent->response->assistant,
            $intent->input->source, $intent->input->revision);
    }
}
