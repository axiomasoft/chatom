<?php

declare(strict_types=1);

namespace Chatom\Spaces;

use Chatom\Attributes\Spi;
use Chatom\Configuration\Contracts\SettingsLookup;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Models\Message;
use LogicException;

/**
 * Base class for a chat space provider (D2). A consumer subclasses this and
 * configures the fluent Space in space(); the space is registered into the
 * central SpaceRegistry by its id. Optional hooks let a space enrich the send
 * pipeline and the message representation without forking the package.
 */
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
abstract class ChatSpaceProvider
{
    private ?SettingsLookup $settings = null;

    /**
     * Configure the space for this provider. Implementations set the id via
     * $space->id(...) and any per-space overrides.
     */
    abstract public function space(Space $space): Space;

    /**
     * Build the space value object from a fresh builder.
     */
    public function resolve(SettingsLookup $settings): Space
    {
        $this->settings = $settings;

        return $this->space(new Space);
    }

    protected function settings(): SettingsLookup
    {
        return $this->settings ?? throw new LogicException(static::class.'::settings() is only available while definitions compile.');
    }

    /**
     * Extra attributes to persist on an outgoing message (space hook, no-op by
     * default).
     *
     * @return array<string, mixed>
     */
    public function fillMessage(MessagePipeData $data): array
    {
        return [];
    }

    /**
     * Extra attributes to expose when presenting a message (space hook, no-op by
     * default).
     *
     * @return array<string, mixed>
     */
    public function presentMessage(Message $message): array
    {
        return [];
    }

    /**
     * Run after the space has been registered (space hook, no-op by default).
     */
    public function booted(Space $space): void {}

    /**
     * Reject a compiled set of spaces this provider cannot live with (space hook, no-op by default). Called once while
     * definitions compile, after every provider resolved and every space froze, on each provider that took part; the
     * spaces are keyed by id. A companion that owns one physical table per connection uses it to fail closed when a
     * second space claims that table.
     *
     * @param  array<string, Space>  $spaces  every compiled space, frozen
     *
     * @throws InvalidConfigurationException to refuse the set; the message names the offending spaces
     */
    public function validate(array $spaces): void {}
}
