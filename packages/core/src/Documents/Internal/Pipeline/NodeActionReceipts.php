<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Pipeline;

use Chatom\Documents\Exceptions\ExtensionInstanceNotFoundException;
use Chatom\Documents\Internal\Data\NodeActionInput;
use Chatom\Documents\Internal\Services\ExtensionActionFingerprint;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Internal\Data\ReceiptCompletion;
use Chatom\Operations\Internal\Data\ReceiptIntent;
use Chatom\Operations\Internal\Data\ReceiptResult;
use Chatom\Operations\Internal\Pipeline\Contracts\ReceiptPolicy;
use Chatom\Operations\Internal\Services\ReceiptActorNamespace;
use Chatom\Operations\Pipeline\OperationContext;

final readonly class NodeActionReceipts implements ReceiptPolicy
{
    public function __construct(private NodeActions $nodes, private AuthorizeInteraction $authorization, private MessageRepository $messages) {}

    public function intent(OperationContext $context): ?ReceiptIntent
    {
        $input = $context->command();
        assert($input instanceof NodeActionInput);

        if ($input->idempotencyKey === null || $input->idempotencyKey === '') {
            return null;
        }
        $node = $context->get(LockedMessageChannel::class)->node;
        $actor = ReceiptActorNamespace::for($input->actor);

        return new ReceiptIntent(actorNamespace: $actor['namespace'], actorId: $actor['id'], operation: 'extension.act', targetKey: 'message:'.$input->messageId.':instance:'.$input->instanceId.':type:'.$node->definition->slug.':v:'.$node->version, clientKey: $input->idempotencyKey, fingerprint: ExtensionActionFingerprint::version1(spaceId: $input->space, actor: $input->actor, messageId: $input->messageId, instanceId: $input->instanceId, extension: $node->definition->slug, version: $node->version, actionId: $input->actionId, value: $input->value));
    }

    public function completion(OperationContext $context): ReceiptCompletion
    {
        $input = $context->command();
        assert($input instanceof NodeActionInput);

        return new ReceiptCompletion(outcome: $context->changed() ? ReceiptCode::Created : ReceiptCode::Unchanged, resourceType: 'extension_instance', resourceId: $input->instanceId, deliveryIntentId: $context->changed() ? 'extension.updated:'.$input->messageId.':'.$input->instanceId.':'.$input->idempotencyKey : null);
    }

    public function replay(OperationContext $context, ReceiptResult $result): void
    {
        $input = $context->command();
        assert($input instanceof NodeActionInput);
        $this->authorization->handle($context);
        $current = $this->messages->findWithTrashed(id: $input->messageId, space: $input->space);

        if (! $current instanceof Message || $current->trashed()) {
            throw ExtensionInstanceNotFoundException::forMessage('Extension instance is not available.');
        }
        $node = $context->get(LockedMessageChannel::class)->node;
        $instance = $node->instance->fresh() ?? $node->instance;
        $context->put(new NodeActionOutcome(state: $this->nodes->replayProjection(handler: $node->handler, message: $current, instance: $instance, actor: $input->actor), data: $this->nodes->resolvedData($instance), version: $node->version));
    }
}
