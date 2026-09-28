<?php

declare(strict_types=1);

namespace Chatom\Presence\Internal\Http\Controllers;

use Chatom\Authorization\Policies\SpacePolicyResolver;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Models\Channel;
use Chatom\Chatom;
use Chatom\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Thin HTTP entry for typing indicators (ephemeral, F10): start/stop touch the
 * PresenceStore key through TypingService and broadcast over the configured
 * driver (Null = silent). Channel lookup goes through the service; no Eloquent
 * calls here.
 */
final class TypingController extends Controller
{
    public function __construct(
        private readonly Chatom $chatom,
        private readonly SpacePolicyResolver $policies,
    ) {}

    /**
     * Mark the actor as typing in a channel (ephemeral, view-authorized).
     */
    public function start(Request $request, string $channel): Response
    {
        $model = $this->resolveChannel($request, $channel);

        $actor = $this->actor($request);

        $this->authorizeOrFail($this->policies->forChannel($model)->view($actor, $model));

        $this->chatom->typing()->start(channel: $model, actor: $actor);

        return response()->noContent();
    }

    /**
     * Clear the actor's typing state in a channel (ephemeral, view-authorized).
     */
    public function stop(Request $request, string $channel): Response
    {
        $model = $this->resolveChannel($request, $channel);

        $actor = $this->actor($request);

        $this->authorizeOrFail($this->policies->forChannel($model)->view($actor, $model));

        $this->chatom->typing()->stop(channel: $model, actor: $actor);

        return response()->noContent();
    }

    private function resolveChannel(Request $request, string $id): Channel
    {
        $channel = $this->chatom->channels()->find(id: $id, space: $this->space($request));

        if (! $channel instanceof Channel) {
            throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$id}].");
        }

        return $channel;
    }
}
