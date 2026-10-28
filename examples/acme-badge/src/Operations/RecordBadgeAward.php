<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Operations;

use Chatom\Events\Contracts\IntegrationEvents;
use Chatom\Events\IntegrationEvent;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\DeliveryWriter;

final readonly class RecordBadgeAward implements Stage
{
    public const string FAMILY = 'acme.badge.awarded.integration';

    public function __construct(private IntegrationEvents $events, private DeliveryWriter $deliveries) {}

    public function handle(OperationContext $context): void
    {
        $fact = $context->get(BadgeAwardedFact::class);
        $event = $this->events->record($context, new IntegrationEvent(
            familyKey: self::FAMILY, occurrenceKey: $fact->awardId,
            subject: 'badge/'.$context->get(MessageSnapshot::class)->channel->value,
            data: $fact->eventData(), resourceRevision: $fact->revision,
        ));
        $this->deliveries->stage($context->space(), DeliverySource::event($event->value), 'acme.badge.notify', 'badge-notifications', [
            'version' => 1, 'destination_revision' => 'badge-notifications-v1', 'audience_policy' => 'badge-service-v1',
            'award' => $fact->eventData(),
        ]);
    }
}
