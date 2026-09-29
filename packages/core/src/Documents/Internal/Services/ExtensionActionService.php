<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Documents\Internal\Data\ExtensionActionResult;
use Chatom\Documents\Internal\Data\NodeActionInput;
use Chatom\Documents\Internal\Pipeline\NodeActionOutcome;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Chatom\Operations\Internal\Pipeline\OperationRunner;
use Chatom\Operations\Internal\Pipeline\OperationStarts;
use Chatom\Operations\Internal\Pipeline\ReceiptVerdict;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Telemetry\Signals;

/** The node-action entry point; authorization, locking, receipts and facts run as stages. */
final readonly class ExtensionActionService
{
    public function __construct(private OperationRunner $runner, private OperationStarts $starts, private SpaceRegistry $spaces, private ScopeResolver $scopes, private Signals $signals) {}

    /** @return array<string, mixed> */
    public function act(
        Message $message,
        string $instanceId,
        string $actionId,
        mixed $value,
        Actor $actor,
        ?string $idempotencyKey = null,
        ?string $space = null,
    ): array {
        return $this->actWithReceipt(
            message: $message,
            instanceId: $instanceId,
            actionId: $actionId,
            value: $value,
            actor: $actor,
            idempotencyKey: $idempotencyKey,
            space: $space,
        )->viewerState;
    }

    public function actWithReceipt(
        Message $message,
        string $instanceId,
        string $actionId,
        mixed $value,
        Actor $actor,
        ?string $idempotencyKey = null,
        ?string $space = null,
    ): ExtensionActionResult {
        $target = $this->spaces->get($this->spaceOf(message: $message, space: $space));
        $input = new NodeActionInput(messageId: (string) $message->getKey(), channelId: (string) $message->getAttribute('channel_id'), space: $target->getId(), instanceId: $instanceId, actionId: $actionId, value: $value, actor: $actor, idempotencyKey: $idempotencyKey === '' ? null : $idempotencyKey);

        try {
            $run = $this->runner->run($this->starts->for(operation: 'node.act', space: $target, actor: $actor, command: $input));
        } catch (ActionNotAllowedException $exception) {
            $this->signals->sendOutcome(operation: 'extension.act', outcome: 'rejected');

            throw $exception;
        } catch (ReceiptConflictException $exception) {
            $this->signals->sendOutcome(operation: 'extension.act', outcome: 'conflict');

            throw $exception;
        }
        $outcome = $run->get(NodeActionOutcome::class);
        $receipt = $run->get(ReceiptVerdict::class)->code;
        $this->signals->sendOutcome(operation: 'extension.act', outcome: $receipt->value);

        return new ExtensionActionResult(version: $outcome->version, data: $outcome->data, viewerState: $outcome->state, receipt: $receipt);
    }

    /**
     * The concrete space name for the child-row lookup: the request selector, then
     * the message discriminator. Unknown names never fall back to default (P03.4).
     */
    private function spaceOf(Message $message, ?string $space): string
    {
        if (is_string($space) && $space !== '') {
            return $this->scopes->requireSpace($space);
        }

        return $this->scopes->spaceIdFromModel($message);
    }
}
