<?php

declare(strict_types=1);

namespace Chatom\Messages;

use Chatom\Actors\Contracts\Actor;
use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Messages\Internal\Reads\ViewerStateProjector as OwnerProjection;
use Chatom\Messages\Models\Message;
use Illuminate\Contracts\Container\Container;

/** @deprecated 1.0 MessageViewerProjection. Host-only compatibility; unreleased announcement, no removal scheduled. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class ViewerProjection
{
    public function __construct(private Container $container) {}

    /**
     * Build the per-message `viewer_state` overlay for the whole page, keyed by
     * message id. A message with no viewer state is omitted (the map stays sparse);
     * the controller stashes `$map[$messageId] ?? []` onto each resource.
     *
     * $channelId ASSUMES A SINGLE-CHANNEL PAGE (the messaging history path): the read
     * overlay and capabilities resolve the member/cursor/channel-type ONCE for it. Do
     * NOT pass a $channelId for a cross-channel/mixed-type page (e.g. a future search
     * resource) — capabilities would be computed against the wrong channel type.
     *
     * @param  iterable<int, Message>  $messages
     * @return array<string, array<string, mixed>> message id => viewer_state
     */
    public function forPage(iterable $messages, Actor $viewer, ?string $space = null, ?string $channelId = null): array
    {
        return (new OwnerProjection($this->container))->forPage($messages, $viewer, $space, $channelId);
    }
}
