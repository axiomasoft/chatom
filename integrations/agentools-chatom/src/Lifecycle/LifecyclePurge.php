<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Lifecycle;

use AgenTools\Chatom\Data\SourceReference;
use Chatom\Messages\Contracts\MessagePurgeMemberV2;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Outbox\OutboxWriter;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;

/** Transactional cleanup coordination only. External irreversible cleanup happens after commit through the relay. */
final readonly class LifecyclePurge implements MessagePurgeMemberV2
{
    public function __construct(private SourceLifecycle $lifecycle, private OutboxWriter $outbox, private SpaceDefinitions $spaces) {}

    public function blocksPurge(SpaceId $space, MessageId $message): bool
    {
        return false;
    }

    public function purge(SpaceId $space, MessageSnapshot $message): void
    {
        $source = SourceReference::fromArray(['owner' => 'chatom', 'id' => $message->id->value, 'channel_id' => $message->channel->value]);
        $event = 'agentools.purge:'.$message->id->value;
        $this->outbox->stage($this->spaces->get($space), 'agentools.chatom.cleanup', $event, ['source' => $source->toArray(), 'watermark' => $message->revision + 1]);
        $this->lifecycle->invalidate($space, $source, $message->revision + 1, $event, 'purge');
    }
}
