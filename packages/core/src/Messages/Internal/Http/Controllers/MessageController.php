<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Http\Controllers;

use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Authorization\Internal\Policies\SpacePolicyResolver;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Channels\Models\Channel;
use Chatom\Http\Internal\Controllers\Controller;
use Chatom\Http\Resources\CursorResourceCollection;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\Http\Resources\MessageResource;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Http\Requests\DeleteMessageRequest;
use Chatom\Messages\Internal\Http\Requests\EditMessageRequest;
use Chatom\Messages\Internal\Http\Requests\SendMessageRequest;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Messages\Models\Message;
use Chatom\Messages\ViewerProjection;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Support\Internal\Values;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\CursorPaginator;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Thin HTTP entry for messages: history reads through MessageService, sends/edits/
 * deletes through MessageService, lookups through the MessageRepository (read
 * side), authorization through the space's policies (SpacePolicyResolver),
 * responses through MessageResource. No Eloquent calls live here.
 */
final class MessageController extends Controller
{
    public function __construct(
        private readonly MessageService $messageService,
        private readonly ChannelService $channels,
        private readonly MessageRepository $messages,
        private readonly SpacePolicyResolver $policies,
        private readonly ViewerProjection $viewerProjection,
        private readonly MessageViewMapper $views,
        private readonly ScopeResolver $scopes,
    ) {}

    /**
     * Cursor-paginated channel history (read, view-authorized).
     */
    public function index(Request $request, string $channel): CursorResourceCollection
    {
        $model = $this->resolveChannel($request, $channel);

        $actor = $this->actor($request);

        $this->authorizeOrFail($this->policies->forChannel($model)->view($actor, $model));

        /** @var CursorPaginator<int, Message> $history */
        $history = $this->messageService->history(
            channel: $model,
            cursor: $this->cursor($request, $this->listScope($request, 'messages', Values::string($model->getKey()))),
            limit: $this->paginationLimit($request),
        );

        $space = $this->space($request);

        $views = $this->views->mapMany($history->items(), $this->scopes->space($this->space($request)));

        // Batch-compute the acting viewer's per-viewer projection (own_reactions +
        // per-extension viewer state) for the whole page alongside the shared
        // nodes — one query per concern, viewer-scoped, never stored (OQ#4).
        $viewerState = $this->viewerProjection->forPage(
            messages: $history->items(),
            viewer: $actor,
            space: $space,
            channelId: Values::string($model->getKey()),
        );

        return CursorResourceCollection::project($history, MessageResource::class, array_map(
            fn (Message $message): MessageResource => MessageResource::make($views[Values::string($message->getKey())])
                ->withViewerState($viewerState[Values::string($message->getKey())] ?? []),
            $history->items(),
        ));
    }

    /**
     * One message by id (read, view-authorized): the same resource and viewer projection
     * as a history element, so a client can hydrate a message a realtime event carried
     * only partially. Pending, hidden and deleted messages are absent, as in history.
     */
    public function show(Request $request, string $message): MessageResource
    {
        $model = $this->resolveMessage($request, $message);

        if ($model->status->isHiddenFromStream()) {
            throw MessageNotFoundException::forMessage("Unknown chatom message [{$message}].");
        }

        $channel = $this->resolveChannel($request, Values::string($model->channel_id));
        $actor = $this->actor($request);

        $this->authorizeOrFail($this->policies->forChannel($channel)->view($actor, $channel));

        $space = $this->space($request);
        $model->loadMissing(resolve(PluginContributions::class)->messageEagerLoads(resolve(SpaceRegistry::class)->get($space ?? 'default')));

        $viewerState = $this->viewerProjection->forPage(
            messages: [$model],
            viewer: $actor,
            space: $space,
            channelId: Values::string($channel->getKey()),
        );

        return MessageResource::make($this->views->map($model, $this->scopes->space($space)))
            ->withViewerState($viewerState[Values::string($model->getKey())] ?? []);
    }

    /**
     * Send a message to a channel (write). Authorization beyond membership lives in
     * the send pipeline (AuthorizeSender); the access layer only requires the
     * actor to be able to view the channel.
     */
    public function store(SendMessageRequest $request, string $channel): JsonResponse
    {
        $model = $this->resolveChannel($request, $channel);

        $this->authorizeOrFail($this->policies->forChannel($model)->view($this->actor($request), $model));

        $message = $this->messageService->send(new SendMessageInput(
            channelId: Values::string($model->getKey()),
            sender: $this->actor($request),
            body: Values::string($request->validated('body') ?? ''),
            content: $request->contentDocument(),
            type: $this->messageType($request),
            space: $this->space($request),
            replyToId: $this->nullableString($request->validated('reply_to_id')),
            parentId: $this->nullableString($request->validated('parent_id')),
            contributions: $request->contributionPayloads(),
            extraData: $request->extraDataPayload(),
            clientMessageId: $this->nullableString($request->validated('client_message_id')),
            mentions: $request->mentionIds(),
            silent: $request->boolean('silent'),
        ));

        return MessageResource::make($this->views->map($message, $this->scopes->space($this->space($request))))
            ->response()
            ->setStatusCode(HttpResponse::HTTP_CREATED);
    }

    /**
     * Edit a message body (write, update-authorized: own + grant).
     */
    public function update(EditMessageRequest $request, string $message): MessageResource
    {
        $model = $this->resolveMessage($request, $message);

        $this->authorizeOrFail(
            $this->policies->forMessage($model)->update($this->actor($request), $model),
            exception: ActionNotAllowedException::class,
        );

        $edited = $this->messageService->edit(
            message: $model,
            data: $request->toData(),
            actor: $this->actor($request),
        );

        $edited->loadMissing(resolve(PluginContributions::class)->messageEagerLoads(resolve(SpaceRegistry::class)->get($this->space($request) ?? 'default')));

        return MessageResource::make($this->views->map($edited, $this->scopes->space($this->space($request))));
    }

    /**
     * Soft-delete a message (write, delete-authorized: own vs any).
     */
    public function destroy(DeleteMessageRequest $request, string $message): Response
    {
        $model = $this->resolveMessage($request, $message);

        $actor = $this->actor($request);

        $this->authorizeOrFail(
            $this->policies->forMessage($model)->delete($actor, $model),
            exception: ActionNotAllowedException::class,
        );

        $this->messageService->delete(
            message: $model,
            actor: $actor,
            scope: $this->deleteScope($request),
            expectedRevision: $request->expectedRevision(),
        );

        return response()->noContent();
    }

    private function messageType(SendMessageRequest $request): MessageType
    {
        $type = $request->validated('type');

        return is_string($type) ? MessageType::from($type) : MessageType::Regular;
    }

    private function deleteScope(Request $request): DeleteScope
    {
        $scope = $request->input('scope');

        return is_string($scope) ? DeleteScope::from($scope) : DeleteScope::SelfOnly;
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Resolve a route-bound channel through the service (space-aware read), 404 on
     * absence.
     */
    private function resolveChannel(Request $request, string $id): Channel
    {
        $channel = $this->channels->find(id: $id, space: $this->space($request));

        if (! $channel instanceof Channel) {
            throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$id}].");
        }

        return $channel;
    }

    /**
     * Resolve a route-bound message through the read repository (space-aware), 404
     * on absence.
     */
    private function resolveMessage(Request $request, string $id): Message
    {
        $message = $this->messages->find(id: $id, space: $this->space($request));

        if (! $message instanceof Message) {
            throw MessageNotFoundException::forMessage("Unknown chatom message [{$id}].");
        }

        return $message;
    }
}
