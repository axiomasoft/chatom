<?php

declare(strict_types=1);

namespace Chatom\Pipeline;

use Chatom\Data\SendMessageData;
use Chatom\Models\Message;
use Chatom\Panels\PanelRegistry;
use Chatom\Support\ChannelTypeRegistry;
use Chatom\Support\Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Pipeline\Pipeline;

/**
 * Runs a SendMessageData command through the configured send pipeline and
 * returns the persisted Message. The pipe list is composed per send:
 *   global pipes (config chatom.pipeline.send_message)
 *   + the channel type's extraPipes
 *   + the panel's extraPipes
 * The PersistMessage pipe is the boundary — pipes before it are synchronous and
 * may reject; pipes after it are side-effects on the stored message.
 *
 * A fresh SendContext is bound per send so PersistMessage can publish the stored
 * Message to the post-boundary pipes (and back to this runner) without a
 * singleton leaking state across sends.
 */
final readonly class SendMessagePipeline
{
    public function __construct(
        private Container $container,
        private PanelRegistry $panels,
        private ChannelTypeRegistry $types,
    ) {}

    public function send(SendMessageData $data): Message
    {
        $context = new SendContext;
        $this->container->instance(SendContext::class, $context);

        $this->container->make(Pipeline::class)
            ->send($data)
            ->through($this->pipes(data: $data))
            ->thenReturn();

        return $context->message();
    }

    /**
     * The ordered pipe FQCNs for this send: the global pipeline, then the channel
     * type's extra pipes, then the panel's extra pipes. Domain extensions append
     * after the core steps without patching the package (F1/D2).
     *
     * @return array<int, class-string>
     */
    private function pipes(SendMessageData $data): array
    {
        $panel = $this->panels->get($data->panel ?? 'default');

        $typePipes = $this->types->has($panel->channelTypeKey())
            ? $this->types->get($panel->channelTypeKey())->extraPipes
            : [];

        return [
            ...Config::pipeline('send_message'),
            ...$typePipes,
            ...$panel->extraPipes(),
        ];
    }
}
