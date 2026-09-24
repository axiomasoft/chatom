<?php

declare(strict_types=1);

namespace Chatom\Jobs;

use Chatom\Contracts\Channels\ChannelRepository;
use Chatom\Exceptions\Channels\ChannelNotFoundException;
use Chatom\Exceptions\NotAMemberException;
use Chatom\Models\Channels\Channel;
use Chatom\Policies\Panels\PanelPolicyResolver;
use Chatom\Support\RestoredScope;
use Chatom\Support\ScopeRehydrator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Reloads a serialized scope on a worker and re-authorizes the actor against the
 * channel at execution (P03.4 / D07). The payload is scalar IDs plus the
 * definition digest — never Request, Container, or live models.
 */
final class ReauthorizeScopedWork implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array{panel_id: string, actor_id: string, definition_digest: string, channel_id: string|null, object_id: string|null}  $scope
     */
    public function __construct(public array $scope) {}

    public function handle(
        ScopeRehydrator $rehydrator,
        ChannelRepository $channels,
        PanelPolicyResolver $policies,
    ): RestoredScope {
        $restored = $rehydrator->restoreFromArray($this->scope);

        if ($restored->identity->channelId === null) {
            return $restored;
        }

        $channel = $channels->find(
            id: $restored->identity->channelId,
            panel: $restored->identity->panelId,
        );

        if (! $channel instanceof Channel) {
            throw new ChannelNotFoundException(
                "Unknown chatom channel [{$restored->identity->channelId}].",
            );
        }

        if (! $policies->forChannel($channel)->view($restored->actor, $channel)) {
            throw new NotAMemberException('This action is unauthorized.');
        }

        return $restored;
    }
}
