<?php

declare(strict_types=1);

namespace Chatom\Messages\Pipeline;

use Chatom\ChannelTypes\ChannelTypeRegistry;
use Chatom\Messages\Message;
use Chatom\Messages\SendMessageData;
use Chatom\Panels\PanelRegistry;
use Chatom\Support\Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\DB;

/**
 * Runs a SendMessageData command through the configured send pipeline and
 * returns the persisted Message. The pipe list is composed per send:
 *   base pipes (panel pipeline override ?? config chatom.pipeline.send_message)
 *   + the channel type's extraPipes
 *   + the panel's extraPipes
 * The PersistMessage pipe is the boundary — pipes before it are synchronous and
 * may reject; pipes after it are side-effects on the stored message.
 *
 * Atomicity (F10): the whole pipeline runs inside a single DB::transaction, so
 * the message row (PersistMessage) and the webhook outbox row (TriggerWebhooks)
 * commit together or not at all. Pre-persist rejections (auth, rate limit,
 * oversized attachment) throw before anything is written and roll the empty
 * transaction back. The realtime/push side-effects (BroadcastMessage,
 * NotifyOfflineMembers) defer their work via DB::afterCommit, so nothing is
 * fanned out for a send that ultimately rolls back, and no slow transport runs
 * while the transaction is open.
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

        DB::transaction(function () use ($data): void {
            $this->container->make(Pipeline::class)
                ->send($data)
                ->through($this->pipes(data: $data))
                ->thenReturn();
        });

        return $context->message();
    }

    /**
     * The ordered pipe FQCNs for this send: the base pipeline (the panel's full
     * pipeline override when set, else the global pipeline), then the channel
     * type's extra pipes, then the panel's extra pipes. A panel REPLACES the base
     * list while extra pipes still append, so domain extensions extend the core
     * steps without patching the package (F1/D2).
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
            ...($panel->pipelineOverride() ?? Config::pipeline('send_message')),
            ...$typePipes,
            ...$panel->extraPipes(),
        ];
    }
}
