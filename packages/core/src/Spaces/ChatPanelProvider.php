<?php

declare(strict_types=1);

namespace Chatom\Spaces;

use Chatom\Messages\Data\SendMessageData;
use Chatom\Messages\Models\Message;

/**
 * Base class for a chat panel provider (D2). A consumer subclasses this and
 * configures the fluent Panel in panel(); the panel is registered into the
 * central PanelRegistry by its id. Optional hooks let a panel enrich the send
 * pipeline and the message representation without forking the package.
 */
abstract class ChatPanelProvider
{
    /**
     * Configure the panel for this provider. Implementations set the id via
     * $panel->id(...) and any per-panel overrides.
     */
    abstract public function panel(Panel $panel): Panel;

    /**
     * Build the panel value object from a fresh builder.
     */
    public function resolve(): Panel
    {
        return $this->panel(new Panel);
    }

    /**
     * Extra attributes to persist on an outgoing message (panel hook, no-op by
     * default).
     *
     * @return array<string, mixed>
     */
    public function fillMessage(SendMessageData $data): array
    {
        return [];
    }

    /**
     * Extra attributes to expose when presenting a message (panel hook, no-op by
     * default).
     *
     * @return array<string, mixed>
     */
    public function presentMessage(Message $message): array
    {
        return [];
    }

    /**
     * Extra MessagePipe classes to append to the send pipeline (panel hook,
     * no-op by default).
     *
     * @return array<int, class-string>
     */
    public function pipes(): array
    {
        return [];
    }

    /**
     * Run after the panel has been registered (panel hook, no-op by default).
     */
    public function booted(Panel $panel): void {}
}
