<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Pipeline;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Operations\Exceptions\PipelineViolationException;
use Chatom\Operations\Internal\Pipeline\Contracts\OperationCommand;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Spaces\Data\SpaceId;

/**
 * The runner's own context object: the OperationContext stages see, plus the bookkeeping only the runner
 * calls (enter/finish). One instance per run; never shared, never bound in the container.
 */
final class RunningOperation implements OperationContext
{
    private Phase $phase = Phase::Prepare;

    private string $stage = '-';

    private object $command;

    /** @var array<class-string, object> */
    private array $facts = [];

    private bool $changed = true;

    private bool $finished = false;

    private bool $mayReplace = true;

    public function __construct(private readonly OperationStart $start)
    {
        $this->command = $start->command;
    }

    public function operation(): string
    {
        return $this->start->operation;
    }

    public function operationId(): string
    {
        return $this->start->operationId;
    }

    public function space(): SpaceId
    {
        return $this->start->space;
    }

    public function connection(): string
    {
        return $this->start->connection;
    }

    public function actor(): ActorRef
    {
        return $this->start->actor;
    }

    public function origin(): ActorKind
    {
        return $this->start->origin;
    }

    public function channelType(): ?string
    {
        return $this->start->channelType;
    }

    /** @return list<string> */
    public function capabilities(): array
    {
        return $this->start->capabilities;
    }

    public function phase(): Phase
    {
        return $this->phase;
    }

    public function command(): object
    {
        return $this->command;
    }

    public function replaceCommand(object $command): void
    {
        if ($this->finished || ! $this->phase->mayReplaceCommand()) {
            throw $this->violation("replaced the command in phase [{$this->phase->value}]; only prepare and validate may");
        }

        if (! $this->mayReplace) {
            throw $this->violation('PIPELINE_IDENTITY_CHANGED replaced the command of a plugin operation; only the owning plugin may');
        }

        if ($command::class !== $this->command::class) {
            throw $this->violation('replaced the command with a '.get_debug_type($command).'; expected '.$this->command::class);
        }

        if ($command instanceof OperationCommand && $this->command instanceof OperationCommand) {
            if ($command->targetSpace() !== $this->command->targetSpace()) {
                throw $this->violation('PIPELINE_IDENTITY_CHANGED changed the target space of the operation');
            }

            $changed = $this->changedIdentity($this->command->identity(), $command->identity());

            if ($changed !== []) {
                throw $this->violation('PIPELINE_IDENTITY_CHANGED changed the identity of the command ['.implode(', ', $changed).']');
            }
        }

        $this->command = $command;
    }

    public function put(object $fact): void
    {
        if (isset($this->facts[$fact::class])) {
            throw $this->violation('overwrote the fact ['.$fact::class.']');
        }

        $this->facts[$fact::class] = $fact;
    }

    public function get(string $fact): object
    {
        $value = $this->facts[$fact] ?? throw $this->violation("read the absent fact [{$fact}]");
        assert($value instanceof $fact);

        return $value;
    }

    public function has(string $fact): bool
    {
        return isset($this->facts[$fact]);
    }

    public function markUnchanged(): void
    {
        if ($this->finished) {
            throw $this->violation('marked a completed operation unchanged');
        }

        if ($this->phase !== Phase::Persist) {
            throw $this->violation("marked the operation unchanged in phase [{$this->phase->value}]; only persist may");
        }

        $this->changed = false;
    }

    public function changed(): bool
    {
        return $this->changed;
    }

    /** @return array<class-string, object> the blackboard, for the operation result */
    public function facts(): array
    {
        return $this->facts;
    }

    /** @internal runner bookkeeping */
    public function enter(Phase $phase, string $stage, bool $mayReplace = true): void
    {
        $this->phase = $phase;
        $this->stage = $stage;
        $this->mayReplace = $mayReplace;
    }

    /** @internal runner bookkeeping: the command and the change flag are frozen from here on */
    public function finish(): void
    {
        $this->finished = true;
    }

    /**
     * @param  array<string, Actor|ActorRef|string|int|null>  $before
     * @param  array<string, Actor|ActorRef|string|int|null>  $after
     * @return list<string> the identity keys whose value differs
     */
    private function changedIdentity(array $before, array $after): array
    {
        $changed = [];

        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
            if (! array_key_exists($key, $before) || ! array_key_exists($key, $after) || ! $this->sameValue($before[$key], $after[$key])) {
                $changed[] = $key;
            }
        }

        return $changed;
    }

    private function sameValue(Actor|ActorRef|string|int|null $before, Actor|ActorRef|string|int|null $after): bool
    {
        if ($before === $after) {
            return true;
        }

        if (($before instanceof Actor || $before instanceof ActorRef) && ($after instanceof Actor || $after instanceof ActorRef)) {
            return $this->ref($before)->equals($this->ref($after));
        }

        return false;
    }

    private function ref(Actor|ActorRef $actor): ActorRef
    {
        return $actor instanceof ActorRef ? $actor : resolve(ActorDirectory::class)->refOf($actor);
    }

    /** @internal */
    public function violation(string $rule): PipelineViolationException
    {
        return PipelineViolationException::because($this->operation(), $this->stage, $rule);
    }
}
