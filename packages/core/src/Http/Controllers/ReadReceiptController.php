<?php

declare(strict_types=1);

namespace Chatom\Http\Controllers;

use Chatom\Chatom;
use Chatom\Contracts\Messages\MessageRepository;
use Chatom\Exceptions\Channels\ChannelNotFoundException;
use Chatom\Http\Requests\MarkReadRequest;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Messages\Message;
use Chatom\Policies\Panels\PanelPolicyResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Thin HTTP entry for read receipts (cursor model, F7): markRead advances the
 * member's cursor through ReadReceiptService; unread reports the count. Channel
 * lookups go through the service, message lookups through the read repository.
 * No Eloquent calls here.
 */
final class ReadReceiptController extends Controller
{
    public function __construct(
        private readonly Chatom $chatom,
        private readonly MessageRepository $messages,
        private readonly PanelPolicyResolver $policies,
    ) {}

    /**
     * Mark a channel read up to a message (write, view-authorized).
     */
    public function store(MarkReadRequest $request, string $channel): JsonResponse
    {
        $model = $this->resolveChannel($request, $channel);

        $actor = $this->actor($request);

        $this->authorizeOrFail($this->policies->forChannel($model)->view($actor, $model));

        $this->chatom->readReceipts()->markRead(
            channel: $model,
            reader: $actor,
            upTo: $this->resolveUpTo($request),
        );

        return new JsonResponse([
            'channel_id' => (string) $model->getKey(),
            'unread_count' => $this->chatom->readReceipts()->unreadCount(channel: $model, actor: $actor),
        ]);
    }

    /**
     * The actor's unread count in a channel (read, view-authorized).
     */
    public function unread(Request $request, string $channel): JsonResponse
    {
        $model = $this->resolveChannel($request, $channel);

        $actor = $this->actor($request);

        $this->authorizeOrFail($this->policies->forChannel($model)->view($actor, $model));

        return new JsonResponse([
            'channel_id' => (string) $model->getKey(),
            'unread_count' => $this->chatom->readReceipts()->unreadCount(channel: $model, actor: $actor),
        ]);
    }

    private function resolveUpTo(MarkReadRequest $request): ?Message
    {
        $id = $request->upToMessageId();

        if ($id === null) {
            return null;
        }

        return $this->messages->find(id: $id, panel: $this->panel($request));
    }

    private function resolveChannel(Request $request, string $id): Channel
    {
        $channel = $this->chatom->channels()->find(id: $id, panel: $this->panel($request));

        if ($channel === null) {
            throw new ChannelNotFoundException("Unknown chatom channel [{$id}].");
        }

        return $channel;
    }
}
