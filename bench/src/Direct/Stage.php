<?php

declare(strict_types=1);

namespace Chatom\Bench\Direct;

/**
 * One timed (or run-to-completion) phase of a direct profile: how many workers, how long to warm up and measure.
 * The suffix qualifies the operation names of the phase (`send:w32`) so one result can carry several phases.
 */
final readonly class Stage
{
    /** @param  float|null  $durationS  null = every worker runs until its iteration returns null */
    public function __construct(
        public string $suffix,
        public int $workers,
        public float $warmupS,
        public ?float $durationS,
    ) {}

    public function qualify(string $op): string
    {
        return $this->suffix === '' ? $op : $op.':'.$this->suffix;
    }

    public function withTiming(?float $warmupS, ?float $durationS): self
    {
        return new self($this->suffix, $this->workers, $warmupS ?? $this->warmupS, $this->durationS === null ? null : ($durationS ?? $this->durationS));
    }

    public function withWorkers(int $workers): self
    {
        return new self($this->suffix, $workers, $this->warmupS, $this->durationS);
    }
}
