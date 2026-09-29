<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Pipeline\SentMessage;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\ReceiptIntentException;
use Chatom\Operations\Internal\Data\ReceiptCompletion;
use Chatom\Operations\Internal\Data\ReceiptIntent;
use Chatom\Operations\Internal\Data\ReceiptResult;
use Chatom\Operations\Internal\Pipeline\Contracts\ReceiptPolicy;
use Chatom\Operations\Internal\Services\MessageReplayGuard;
use Chatom\Operations\Internal\Services\MessageSendFingerprint;
use Chatom\Operations\Internal\Services\ReceiptActorNamespace;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Spaces\Contracts\SpaceDefinitions;

final readonly class SendMessageReceipts implements ReceiptPolicy
{
    public function __construct(
        private MessageRepository $messages,
        private MessageReplayGuard $replays,
        private SpaceDefinitions $spaces,
    ) {}

    public function intent(OperationContext $context): ?ReceiptIntent
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);
        $clientKey = $data->clientMessageId;

        if ($clientKey === null || $clientKey === '') {
            return null;
        }

        $actor = ReceiptActorNamespace::for($data->sender);

        return new ReceiptIntent(
            actorNamespace: $actor['namespace'],
            actorId: $actor['id'],
            operation: 'message.send',
            targetKey: 'channel:'.$data->channelId,
            clientKey: $clientKey,
            fingerprint: MessageSendFingerprint::version1($data, $context->space()->value),
        );
    }

    public function completion(OperationContext $context): ReceiptCompletion
    {
        $id = (string) $context->get(SentMessage::class)->message->getKey();

        return new ReceiptCompletion(
            outcome: ReceiptCode::Created,
            resourceType: 'message',
            resourceId: $id,
            deliveryIntentId: 'message.created:'.$id,
        );
    }

    public function replay(OperationContext $context, ReceiptResult $result): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);
        $receipt = $result->receipt ?? throw ReceiptIntentException::forMessage('Committed send receipt has no message.');
        $space = $this->spaces->get($context->space());
        $resourceId = $receipt->resource_id;
        $message = is_string($resourceId) && $resourceId !== ''
            ? $this->messages->findWithTrashed(id: $resourceId, space: $space->getId())
            : null;

        $context->put(new SentMessage($this->replays->message(
            space: $space,
            actor: $data->sender,
            channelId: $data->channelId,
            message: $message,
            receipt: $receipt,
        )));
    }
}
