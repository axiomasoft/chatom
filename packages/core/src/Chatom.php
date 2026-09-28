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
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Exceptions\UnknownSpaceException;
use Chatom\Spaces\Space;
use Chatom\Spaces\SpaceRegistry;

/**
 * The public entry point and façade target for the whole chat domain (Appendix C):
 * one object that hands out the six orchestration services and the space registry,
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
        private SpaceRegistry $spaces,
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
     * A registered space by name (F6); the default space resolves under 'default'.
     *
     * @throws UnknownSpaceException when the space is unknown
     */
    public function space(string $name = 'default'): Space
    {
        return $this->spaces->get($name);
    }

    /**
     * The central space registry (F6).
     */
    public function spaces(): SpaceRegistry
    {
        return $this->spaces;
    }

    /**
     * Register a space into the registry at runtime, either from a configured
     * provider or a ready-built space value object.
     */
    public function registerSpace(ChatSpaceProvider|Space $space): void
    {
        if ($space instanceof ChatSpaceProvider) {
            $this->spaces->registerProvider($space);

            return;
        }

        $this->spaces->register($space);
    }
}
