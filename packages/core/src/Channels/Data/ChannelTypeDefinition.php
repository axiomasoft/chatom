<?php

declare(strict_types=1);

namespace Chatom\Channels\Data;

use Chatom\Attributes\Spi;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Members\Enums\MemberRole;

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
     * Hydrate a definition from a plain config array (config-cache safe: scalars,
     * arrays and strings only). Missing keys fall back to the constructor defaults.
     *
     * @param  array<string, mixed>  $config
     */
    public static function fromArray(array $config): self
    {
        return new self(
            typingEvents: (bool) ($config['typing_events'] ?? true),
            readEvents: (bool) ($config['read_events'] ?? true),
            reactions: (bool) ($config['reactions'] ?? true),
            threads: (bool) ($config['threads'] ?? false),
            attachments: (bool) ($config['attachments'] ?? true),
            slowModeSeconds: (int) ($config['slow_mode_seconds'] ?? 0),
            grants: $config['grants'] ?? [],
            extraPipes: $config['extra_pipes'] ?? [],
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
