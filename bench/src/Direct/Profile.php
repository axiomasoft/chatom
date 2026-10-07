<?php

declare(strict_types=1);

namespace Chatom\Bench\Direct;

use Chatom\Bench\Dataset\Layout;
use Chatom\Bench\Dataset\Tier;

/**
 * A direct (in-process) load profile. The runner forks `Stage::$workers` children; every child calls {@see boot()}
 * once and then {@see iteration()} in a loop. Inputs (ids, cursors) are computed in `boot()` or `prepare()`, never inside
 * the loop. A profile talks to the package only through public contracts; raw SQL is allowed solely to prepare inputs.
 */
abstract class Profile
{
    public function __construct(protected readonly Tier $tier, protected readonly Layout $layout) {}

    /** Catalog id, e.g. `D-SEND-MANY`. */
    abstract public function id(): string;

    /** Operation whose p95 the gates compare (qualified with the stage suffix when the profile has several stages). */
    abstract public function primaryOp(): string;

    /** Operation name charged with a failed iteration. */
    abstract public function opName(): string;

    /** @return list<Stage> */
    public function stages(): array
    {
        [$warmup, $duration] = Timing::for($this->tier);

        return [new Stage('', $this->workers(), $warmup, $duration)];
    }

    /** Default worker count of a single-stage profile. */
    protected function workers(): int
    {
        return 16;
    }

    /** Parent process, before the workers fork: reset or seed whatever the stage consumes. */
    public function prepare(Stage $stage): void {}

    /** Child process, after each iteration: microseconds to wait (outside the measurement), for open-loop pacing. */
    public function pace(int $worker, float $elapsedMs): int
    {
        return 0;
    }

    /** Child process, once: compute this worker's inputs. */
    public function boot(int $worker, Stage $stage): void {}

    /** Child process, in a loop. Returns the operation name, or null when the worker has nothing left to do. */
    abstract public function iteration(int $worker): ?string;

    /** Parent process, after the workers exited. */
    public function finish(Stage $stage): void {}

    /** @return array<string, mixed> profile parameters recorded in the result */
    public function params(): array
    {
        return [];
    }

    /** @return array{command_exit: int|null, pending: int, cleanup_status: string, staging_keys?: list<string>, remaining_keys?: list<string>}|null operation outcome, separate from workload inputs */
    public function outcome(): ?array
    {
        return null;
    }

    /**
     * Queue/outbox lag of the last stage, when the profile has one.
     *
     * @return array{lag_p95_ms: float, retries: int, dlq: int}|null
     */
    public function queue(string $since): ?array
    {
        return null;
    }
}
