<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Models\Message;
use Chatom\Messages\Pipeline\SentMessage;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\ReceiptIntentException;
use Chatom\Operations\Internal\Data\ReceiptCompletion;
use Chatom\Operations\Internal\Data\ReceiptIntent;
use Chatom\Operations\Internal\Data\ReceiptResult;
use Chatom\Operations\Internal\Pipeline\Contracts\ReceiptStrategy;
use Chatom\Operations\Internal\Services\MessageReplayGuard;
use Chatom\Operations\Internal\Services\MessageSendFingerprint;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Support\Internal\Values;

final readonly class SendMessageReceipts implements ReceiptStrategy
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

        $actor = resolve(ActorDirectory::class)->refOf($data->sender);

        return new ReceiptIntent(
            actor: $actor,
            operation: 'message.send',
            targetKey: 'channel:'.$data->channelId,
            clientKey: $clientKey,
            fingerprint: MessageSendFingerprint::version1($data, $context->space()->value),
        );
    }

    public function completion(OperationContext $context): ReceiptCompletion
    {
        $id = Values::string($context->get(SentMessage::class)->message->getKey());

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

        // The row as it is now: a plain read here may answer from the transaction's snapshot (MySQL repeatable read)
        // taken before the channel lock and miss a hide, delete or purge committed since.
        if ($message instanceof Message) {
            $message = $message->newQuery()->withTrashed()->whereKey($message->getKey())->lockForUpdate()->first();
        }

        $context->put(new SentMessage($this->replays->message(
            space: $space,
            actor: $data->sender,
            channelId: $data->channelId,
            message: $message,
            receipt: $receipt,
        )));
    }
}
