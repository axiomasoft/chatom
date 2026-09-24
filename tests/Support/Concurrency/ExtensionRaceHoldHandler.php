<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Concurrency;

use Chatom\Contracts\Chatable;
use Chatom\Contracts\Extensions\ExtensionHandler;
use Chatom\Contracts\Extensions\ProjectsActionState;
use Chatom\Tests\Fixtures\Extensions\CounterHandler;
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
