<?php

declare(strict_types=1);

namespace Chatom\Channels\Data;

use Chatom\Attributes\Spi;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Contracts\MessagePipe;

/**
 * Behaviour-and-policy value object for a channel type (ADR-005). Holds ONLY
 * cheap, synchronous, app-global config: feature toggles, slow-mode, and the
 * role->action grant matrix (F4 config-flag honesty). Infra-dependent features
 * (push, search, automod) are NOT modelled here — they live as driver bindings.
 *
 * Strictly orthogonal to a Space (ADR-006/F1): a space references a type, it
 * does not absorb this configuration.
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
final readonly class ChannelTypeDefinition
{
    /**
     * @param  array<string, array<int, string>>  $grants  MemberRole value => list of ChannelAction values
     * @param  array<int, class-string>  $extraPipes  additional MessagePipe FQCNs appended to the send pipeline
     */
    public function __construct(
        public bool $typingEvents = true,
        public bool $readEvents = true,
        public bool $reactions = true,
        public bool $threads = false,
        public bool $attachments = true,
        public int $slowModeSeconds = 0,
        public array $grants = [],
        public array $extraPipes = [],
    ) {}

    /**
     * Whether the given role is granted the given action for this channel type.
     */
    public function allows(MemberRole $role, ChannelAction|string $action): bool
    {
        $actionValue = $action instanceof ChannelAction ? $action->value : $action;

        return in_array(needle: $actionValue, haystack: $this->grants[$role->value] ?? [], strict: true);
    }

    /**
     * Compile a definition through the typed reader with aggregate diagnostics.
     */
    public static function fromReader(ConfigReader $config): self
    {
        return new self(
            typingEvents: $config->bool('typing_events', true),
            readEvents: $config->bool('read_events', true),
            reactions: $config->bool('reactions', true),
            threads: $config->bool('threads', false),
            attachments: $config->bool('attachments', true),
            slowModeSeconds: $config->int('slow_mode_seconds', 0, 0, 86_400),
            grants: $config->stringListMap('grants', [], array_column(MemberRole::cases(), 'value'), array_column(ChannelAction::cases(), 'value')),
            extraPipes: $config->classList('extra_pipes', [], MessagePipe::class),
        );
    }

    /**
     * Immutable copy with the provided fields overridden.
     *
     * @param  array<string, array<int, string>>|null  $grants
     * @param  array<int, class-string>|null  $extraPipes
     */
    public function with(
        ?bool $typingEvents = null,
        ?bool $readEvents = null,
        ?bool $reactions = null,
        ?bool $threads = null,
        ?bool $attachments = null,
        ?int $slowModeSeconds = null,
        ?array $grants = null,
        ?array $extraPipes = null,
    ): self {
        return new self(
            typingEvents: $typingEvents ?? $this->typingEvents,
            readEvents: $readEvents ?? $this->readEvents,
            reactions: $reactions ?? $this->reactions,
            threads: $threads ?? $this->threads,
            attachments: $attachments ?? $this->attachments,
            slowModeSeconds: $slowModeSeconds ?? $this->slowModeSeconds,
            grants: $grants ?? $this->grants,
            extraPipes: $extraPipes ?? $this->extraPipes,
        );
    }
}
