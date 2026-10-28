<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Operations;

use Chatom\Operations\Contracts\ReceiptPolicy;
use Chatom\Operations\Data\ReceiptReplay;
use Chatom\Operations\Data\ReceiptRequest;
use Chatom\Operations\Data\ReceiptResource;
use Chatom\Operations\Pipeline\OperationContext;
use LogicException;

final class BadgeReceiptPolicy implements ReceiptPolicy
{
    public function intent(OperationContext $context): ?ReceiptRequest
    {
        $command = $context->command();

        if (! $command instanceof AwardBadgeCommand) {
            throw new LogicException('BADGE_COMMAND_REQUIRED');
        }

        return new ReceiptRequest(
            targetKey: json_encode([$command->messageId, $command->instanceId], JSON_THROW_ON_ERROR),
            clientKey: $command->clientKey,
            intent: ['message' => $command->messageId, 'instance' => $command->instanceId, 'title' => $command->title],
        );
    }

    public function completion(OperationContext $context): ReceiptResource
    {
        return new ReceiptResource('acme.badge.award', $context->get(BadgeAwardedFact::class)->awardId);
    }

    public function replay(OperationContext $context, ReceiptReplay $replay): void
    {
        // A receipt identifies the earlier result. Replay does not recreate a fact or repeat its effects.
    }
}
