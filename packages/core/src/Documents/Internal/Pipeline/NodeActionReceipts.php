<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Data\AuthorizedChannel;
use Chatom\Documents\Exceptions\ExtensionInstanceNotFoundException;
use Chatom\Documents\Internal\Data\NodeActionInput;
use Chatom\Documents\Internal\Services\ExtensionActionFingerprint;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Reads\ReadVisibilityRule as MessageVisibility;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Internal\Data\ReceiptCompletion;
use Chatom\Operations\Internal\Data\ReceiptIntent;
use Chatom\Operations\Internal\Data\ReceiptResult;
use Chatom\Operations\Internal\Pipeline\Contracts\CommittedReceiptStrategy;
use Chatom\Operations\Pipeline\OperationContext;
use Packman\Attributes\Internal;

#[Internal]
final readonly class NodeActionReceipts implements CommittedReceiptStrategy
{
    public function __construct(private NodeActions $nodes, private AuthorizeInteraction $authorization, private MessageRepository $messages) {}

    public function intent(OperationContext $context): ?ReceiptIntent
    {
        $input = $context->command();
        assert($input instanceof NodeActionInput);

        if ($input->idempotencyKey === null || $input->idempotencyKey === '') {
            return null;
        }
        $node = $context->has(LockedNodeAction::class) ? $context->get(LockedNodeAction::class)->node : $context->get(LockedMessageChannel::class)->node;
        $actor = resolve(ActorDirectory::class)->refOf($input->actor);

        return new ReceiptIntent(actor: $actor, operation: 'extension.act', targetKey: 'message:'.$input->messageId.':instance:'.$input->instanceId.':type:'.$node->definition->slug.':v:'.$node->version, clientKey: $input->idempotencyKey, fingerprint: ExtensionActionFingerprint::version1(spaceId: $input->space, actor: $input->actor, messageId: $input->messageId, instanceId: $input->instanceId, extension: $node->definition->slug, version: $node->version, actionId: $input->actionId, value: $input->value));
    }

    public function completion(OperationContext $context): ReceiptCompletion
    {
        $input = $context->command();
        assert($input instanceof NodeActionInput);

        return new ReceiptCompletion(outcome: $context->changed() ? ReceiptCode::Created : ReceiptCode::Unchanged, resourceType: 'extension_instance', resourceId: $input->instanceId, deliveryIntentId: $context->changed() ? 'extension.updated:'.$context->operationId() : null);
    }

    public function replay(OperationContext $context, ReceiptResult $result): void
    {
        $input = $context->command();
        assert($input instanceof NodeActionInput);

        if ($context->has(LockedNodeAction::class)) {
            $projection = $this->nodes->replayOwned($context);
            $context->put(new NodeActionOutcome($projection->responseState, $projection->sharedData, $context->get(LockedNodeAction::class)->node->version));

            return;
        }

        if (! $context->has(AuthorizedChannel::class)) {
            $this->authorization->handle($context);
        }
        $current = $this->messages->findWithTrashed(id: $input->messageId, space: $input->space);

        // The row as committed now (a plain read may answer from a snapshot older than the lock), and only while the
        // stream shows it: a replay of an action on a message hidden or deleted since projects nothing of it.
        if ($current instanceof Message) {
            $current = $this->messages->lockCurrent($current);
        }

        if (! $current instanceof Message || ! MessageVisibility::stream()->shows($current)) {
            throw ExtensionInstanceNotFoundException::forMessage('Extension instance is not available.');
        }
        $node = $context->get(LockedMessageChannel::class)->node;
        $projection = $this->nodes->replayResult($node->handler, $current, $node->instance, $input->actor);
        $context->put(new NodeActionOutcome($projection->responseState, $projection->sharedData, $node->version));
    }
}
