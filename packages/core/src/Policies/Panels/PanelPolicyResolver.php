<?php

declare(strict_types=1);

namespace Chatom\Policies\Panels;

use Chatom\Models\Channels\Channel;
use Chatom\Models\Messages\Message;
use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Chatom\Policies\Channels\ChannelPolicy;
use Chatom\Policies\Messages\MessagePolicy;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/**
 * Resolves the policy to use for a given channel/message: a panel may swap in its
 * own policy (custom logic on top of the channel-type grants), otherwise the
 * default policy is used (panel-override ?? global). The model's `panel`
 * discriminator selects the panel; an unknown/missing one falls back to default.
 *
 * The override class extends the matching default policy, so the return type holds
 * covariantly. Controllers resolve the policy from the already-loaded model.
 */
final readonly class PanelPolicyResolver
{
    public function __construct(
        private Container $container,
        private PanelRegistry $panels,
    ) {}

    public function forChannel(Channel $channel): ChannelPolicy
    {
        /** @var ChannelPolicy $policy */
        $policy = $this->container->make(
            $this->classFor(model: $channel, entity: 'channel', default: ChannelPolicy::class),
        );

        return $policy;
    }

    public function forMessage(Message $message): MessagePolicy
    {
        /** @var MessagePolicy $policy */
        $policy = $this->container->make(
            $this->classFor(model: $message, entity: 'message', default: MessagePolicy::class),
        );

        return $policy;
    }

    /**
     * The policy class for a model's panel and entity key: the panel override wins,
     * else the default policy class. A panel override must extend the matching
     * default policy (the return type holds covariantly); a foreign class is a
     * configuration error and fails loudly rather than at the eventual method call.
     *
     * @param  class-string  $default
     * @return class-string
     */
    private function classFor(Channel|Message $model, string $entity, string $default): string
    {
        $class = $this->panelOf($model)->policyFor($entity) ?? $default;

        if (! is_a($class, $default, true)) {
            throw new InvalidArgumentException(
                "Panel policy [{$class}] for [{$entity}] must extend [{$default}].",
            );
        }

        return $class;
    }

    /**
     * The panel that owns a model, by its `panel` discriminator. A non-string or
     * unregistered value falls back to the default panel.
     */
    private function panelOf(Channel|Message $model): Panel
    {
        $name = $model->getAttribute('panel');

        if (! is_string($name) || ! $this->panels->has($name)) {
            return $this->panels->default();
        }

        return $this->panels->get($name);
    }
}
