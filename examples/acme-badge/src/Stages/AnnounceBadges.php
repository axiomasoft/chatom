<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Stages;

use Acme\ChatomBadge\Events\BadgeAwarded;
use Chatom\Messages\Pipeline\PersistedMessage;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Illuminate\Contracts\Events\Dispatcher;

final readonly class AnnounceBadges implements Stage
{
    public function __construct(private Dispatcher $events) {}

    public function handle(OperationContext $context): void
    {
        foreach ($context->get(ValidatedBadges::class)->titles as $instance => $title) {
            $this->events->dispatch(new BadgeAwarded(
                space: $context->space()->value,
                messageId: $context->get(PersistedMessage::class)->message->id->value,
                instanceId: $instance, title: $title,
            ));
        }
    }
}
