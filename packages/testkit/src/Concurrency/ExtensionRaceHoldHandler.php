<?php

declare(strict_types=1);

namespace Chatom\Testkit\Concurrency;

use Chatom\Actors\Contracts\Chatable;
use Chatom\Documents\Contracts\ExtensionHandler;
use Chatom\Documents\Contracts\ProjectsActionState;
use Chatom\Testkit\Fixtures\Extensions\CounterHandler;
use Illuminate\Database\Eloquent\Model;

/**
 * Runs the counter transition, then holds actor A inside the still-open
 * receipt transaction so a second session blocks on the receipt key.
 */
final readonly class ExtensionRaceHoldHandler implements ExtensionHandler, ProjectsActionState
{
    public function __construct(private CounterHandler $counter) {}

    public function handle(string $actionId, mixed $value, Model $instance, Chatable $actor): array
    {
        $state = $this->counter->handle(
            actionId: $actionId,
            value: $value,
            instance: $instance,
            actor: $actor,
        );

        /** @var array<string, mixed> $payload */
        $payload = app('extension-race-payload');

        if (($payload['role'] ?? null) === 'A') {
            MessageRaceHoldPipe::signalAndWait($payload);
        }

        return $state;
    }

    public function projectAction(Model $instance, Chatable $actor): array
    {
        return $this->counter->projectAction(instance: $instance, actor: $actor);
    }
}
