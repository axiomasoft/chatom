<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Ops;

use Chatom\Operations\Contracts\ReceiptPolicy;
use Chatom\Operations\Data\ReceiptReplay;
use Chatom\Operations\Data\ReceiptRequest;
use Chatom\Operations\Data\ReceiptResource;
use Chatom\Operations\Pipeline\OperationContext;

final class TouchReceipts implements ReceiptPolicy
{
    public function intent(OperationContext $context): ?ReceiptRequest
    {
        $command = $context->command();
        assert($command instanceof TouchCommand);

        return $command->clientKey === null ? null : new ReceiptRequest('touch:'.$command->label, $command->clientKey, ['label' => $command->label]);
    }

    public function completion(OperationContext $context): ReceiptResource
    {
        return new ReceiptResource('ops_touch', $context->get(Touched::class)->id);
    }

    public function replay(OperationContext $context, ReceiptReplay $replay): void
    {
        $context->put(new Touched((string) $replay->resourceId));
    }
}
