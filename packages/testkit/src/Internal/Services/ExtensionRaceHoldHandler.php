<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Documents\Contracts\ExtensionHandler;
use Chatom\Documents\Contracts\ProjectsActionState;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Models\Message;
use Chatom\Testkit\Internal\Support\StoredValue;
use Illuminate\Database\Eloquent\Model;
use UnexpectedValueException;

/**
 * Runs the counter transition, then holds actor A inside the still-open
 * receipt transaction so a second session blocks on the receipt key.
 */
final readonly class ExtensionRaceHoldHandler implements ExtensionHandler, ProjectsActionState
{
    public function __construct(private CounterHandler $counter) {}

    public function handle(string $actionId, mixed $value, Model $instance, Actor $actor): array
    {
        $state = $this->counter->handle(
            actionId: $actionId,
            value: $value,
            instance: $instance,
            actor: $actor,
        );

        /** @var array<string, mixed> $payload */
        $payload = resolve('extension-race-payload');

        if (($payload['inspect_document'] ?? false) === true) {
            $message = $instance->getRelation('message');

            if (! $message instanceof Message) {
                throw new UnexpectedValueException('Counter instance has no message.');
            }
            $nodes = MessageDocument::fromArray(StoredValue::map($message->getAttribute('content')))->extensionNodes();
            $state['document_label'] = StoredValue::map($nodes[0]['data'] ?? [])['label'] ?? null;
        }

        if (($payload['role'] ?? null) === 'A') {
            MessageRaceHoldStage::signalAndWait($payload);
        }

        return $state;
    }

    public function projectAction(Model $instance, Actor $actor): array
    {
        return $this->counter->projectAction(instance: $instance, actor: $actor);
    }
}
