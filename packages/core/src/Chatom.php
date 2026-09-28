<?php

declare(strict_types=1);

namespace Chatom;

use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Pins\Internal\Services\PinService;
use Chatom\Reactions\Internal\Services\ReactionService;
use Chatom\ReadState\ReadReceiptService;
use Chatom\Realtime\Internal\Services\PresenceService;
use Chatom\Realtime\Internal\Services\TypingService;
use Chatom\Spaces\ChatPanelProvider;
use Chatom\Spaces\Exceptions\UnknownPanelException;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelRegistry;

/**
 * The public entry point and façade target for the whole chat domain (Appendix C):
 * one object that hands out the six orchestration services and the panel registry,
 * so consumers reach every capability through `Chatom::messages()->send(...)` etc.
 * without wiring each service by hand. It is a thin accessor — all behaviour lives
 * in the injected services; this only exposes them.
 */
final readonly class Chatom
{
    public function __construct(
        private ChannelService $channels,
        private MessageService $messages,
        private ReactionService $reactions,
        private PinService $pins,
        private ReadReceiptService $readReceipts,
        private TypingService $typing,
        private PresenceService $presence,
        private PanelRegistry $panels,
    ) {}

    public function channels(): ChannelService
    {
        return $this->channels;
    }

    public function messages(): MessageService
    {
        return $this->messages;
    }

    public function reactions(): ReactionService
    {
        return $this->reactions;
    }

    public function pins(): PinService
    {
        return $this->pins;
    }

    public function readReceipts(): ReadReceiptService
    {
        return $this->readReceipts;
    }

    public function typing(): TypingService
    {
        return $this->typing;
    }

    public function presence(): PresenceService
    {
        return $this->presence;
    }

    /**
     * A registered panel by name (F6); the default panel resolves under 'default'.
     *
     * @throws UnknownPanelException when the panel is unknown
     */
    public function panel(string $name = 'default'): Panel
    {
        return $this->panels->get($name);
    }

    /**
     * The central panel registry (F6).
     */
    public function panels(): PanelRegistry
    {
        return $this->panels;
    }

    /**
     * Register a panel into the registry at runtime, either from a configured
     * provider or a ready-built panel value object.
     */
    public function registerPanel(ChatPanelProvider|Panel $panel): void
    {
        if ($panel instanceof ChatPanelProvider) {
            $this->panels->registerProvider($panel);

            return;
        }

        $this->panels->register($panel);
    }
}
