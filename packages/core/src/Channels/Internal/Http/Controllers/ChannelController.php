<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Http\Controllers;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Authorization\Internal\Policies\SpacePolicyResolver;
use Chatom\Channels\Data\ChannelView;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Internal\Data\CreateChannelInput;
use Chatom\Channels\Internal\Data\QueryChannelsInput;
use Chatom\Channels\Internal\Http\Requests\ChannelRevisionRequest;
use Chatom\Channels\Internal\Http\Requests\CreateChannelRequest;
use Chatom\Channels\Internal\Http\Requests\UpdateChannelRequest;
use Chatom\Channels\Internal\Http\Resources\ChannelResource;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Channels\Internal\Views\ChannelViewMapper;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Http\Internal\Controllers\Controller;
use Chatom\Http\Internal\Requests\BodylessRequest;
use Chatom\Http\Resources\CursorResourceCollection;
use Chatom\Members\Internal\Http\Requests\AddMemberRequest;
use Chatom\Members\Internal\Http\Resources\MemberResource;
use Chatom\Members\Internal\Views\MemberViewMapper;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Support\Internal\Values;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\CursorPaginator;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Thin HTTP entry for channels: reads go through ChannelService (and its
 * repository), writes through ChannelService, authorization through the space's
 * channel policy (SpacePolicyResolver), and every response is a Resource. No
 * Eloquent calls live here.
 */
final class ChannelController extends Controller
{
    /**
     * The actor type REST member ids (`user_id`, `member_ids`, `{member}`) name:
     * the type the bundled user provider registers.
     */
    private const string MEMBER_TYPE = 'user';

    public function __construct(
        private readonly PaginationLimits $pagination,
        private readonly ChannelService $channels,
        private readonly SpacePolicyResolver $policies,
        private readonly ChannelViewMapper $views,
        private readonly MemberViewMapper $memberViews,
        private readonly ScopeResolver $scopes,
        private readonly ActorDirectory $actors,
    ) {}

    /**
     * Cursor-paginated channels the actor belongs to (read).
     */
    public function index(Request $request): CursorResourceCollection
    {
        $channels = $this->channels->query(
            actor: $this->actor($request),
            criteria: new QueryChannelsInput(
                type: is_string($request->input('type')) ? $request->input('type') : null,
                space: $this->space($request),
                includeArchived: $request->boolean('include_archived'),
                cursor: $this->cursor($request, $this->listScope($request, 'channels', (string) $this->actor($request)->getChatomId())),
                limit: $this->paginationLimit($request) ?? $this->pagination->defaultLimit,
            ),
        );

        /** @var CursorPaginator<int, Channel> $channels */
        return CursorResourceCollection::project($channels, ChannelResource::class, array_map(fn (Channel $channel): ChannelView => $this->views->map($channel, $this->scopes->space($this->space($request))), $channels->items()));
    }

    /**
     * Create a channel with the actor as Owner (write).
     */
    public function store(CreateChannelRequest $request): JsonResponse
    {
        $channel = $this->channels->create(new CreateChannelInput(
            type: Values::string($request->validated('type')),
            createdBy: $this->actors->refOf($this->actor($request)),
            space: $this->space($request),
            name: is_string($request->validated('name')) ? $request->validated('name') : null,
            memberIds: array_map(static fn (string|int $id): ActorRef => ActorRef::of(self::MEMBER_TYPE, $id), array_values($request->memberIds())),
            extraData: $request->extraDataPayload(),
            settings: $request->settingsPayload(),
        ));

        return ChannelResource::make($this->views->map($channel, $this->scopes->space($this->space($request))))
            ->response()
            ->setStatusCode(HttpResponse::HTTP_CREATED);
    }

    /**
     * A single channel (read, view-authorized).
     */
    public function show(Request $request, string $channel): ChannelResource
    {
        $model = $this->resolveChannel($request, $channel);

        $this->authorizeOrFail($this->policies->forChannel($model)->view($this->actor($request), $model));

        return ChannelResource::make($this->views->map($model, $this->scopes->space($this->space($request))));
    }

    /**
     * Apply a partial channel update (write, update-authorized).
     */
    public function update(UpdateChannelRequest $request, string $channel): ChannelResource
    {
        $model = $this->resolveChannel($request, $channel);

        $this->authorizeOrFail(
            $this->policies->forChannel($model)->update($this->actor($request), $model),
            exception: ActionNotAllowedException::class,
        );

        $updated = $this->channels->update(
            channel: $model,
            attributes: $request->channelAttributes(),
            actor: $this->actor($request),
            expectedRevision: $request->expectedRevision(),
        );

        return ChannelResource::make($this->views->map($updated, $this->scopes->space($this->space($request))));
    }

    /**
     * Soft-delete a channel (write, delete-authorized).
     */
    public function destroy(ChannelRevisionRequest $request, string $channel): Response
    {
        $model = $this->resolveChannel($request, $channel);

        $this->authorizeOrFail(
            $this->policies->forChannel($model)->delete($this->actor($request), $model),
            exception: ActionNotAllowedException::class,
        );

        $this->channels->delete($model, $this->actor($request), $request->expectedRevision());

        return response()->noContent();
    }

    /**
     * Add a member to a channel (write, addMember-authorized).
     */
    public function storeMember(AddMemberRequest $request, string $channel): JsonResponse
    {
        $model = $this->resolveChannel($request, $channel);
        $target = $this->member($request, $model, $request->targetUserId());

        $this->authorizeOrFail(
            $this->policies->forChannel($model)->addMember(
                caller: $this->actor($request),
                channel: $model,
                target: $target,
            ),
            exception: ActionNotAllowedException::class,
        );

        $member = $this->channels->addMember(
            channel: $model,
            actor: $target,
            role: $request->role(),
            caller: $this->actor($request),
        );

        return MemberResource::make($this->memberViews->map($member))
            ->response()
            ->setStatusCode(HttpResponse::HTTP_CREATED);
    }

    /**
     * Remove a member from a channel (write, removeMember-authorized).
     */
    public function destroyMember(BodylessRequest $request, string $channel, string $member): Response
    {
        $model = $this->resolveChannel($request, $channel);
        $target = $this->member($request, $model, $member);

        $this->authorizeOrFail(
            $this->policies->forChannel($model)->removeMember(
                caller: $this->actor($request),
                channel: $model,
                target: $target,
            ),
            exception: ActionNotAllowedException::class,
        );

        $this->channels->removeMember(
            channel: $model,
            actor: $target,
            caller: $this->actor($request),
        );

        return response()->noContent();
    }

    /**
     * Archive a channel (write, delete-authorized).
     */
    public function archive(ChannelRevisionRequest $request, string $channel): ChannelResource
    {
        $model = $this->resolveChannel($request, $channel);

        $this->authorizeOrFail(
            $this->policies->forChannel($model)->delete($this->actor($request), $model),
            exception: ActionNotAllowedException::class,
        );

        return ChannelResource::make($this->views->map($this->channels->archive($model, $this->actor($request), $request->expectedRevision()), $this->scopes->space($this->space($request))));
    }

    /**
     * Unarchive a channel (write, delete-authorized).
     */
    public function unarchive(ChannelRevisionRequest $request, string $channel): ChannelResource
    {
        $model = $this->resolveChannel($request, $channel);

        $this->authorizeOrFail(
            $this->policies->forChannel($model)->delete($this->actor($request), $model),
            exception: ActionNotAllowedException::class,
        );

        return ChannelResource::make($this->views->map($this->channels->unarchive($model, $this->actor($request), $request->expectedRevision()), $this->scopes->space($this->space($request))));
    }

    /**
     * Resolve a REST member id through the configured actor providers, so the
     * services and policies see the provider's own actor. Callers that cannot
     * view the channel get 403 first: an unknown id (404) must not leak to them.
     */
    private function member(Request $request, Channel $channel, string $id): Actor
    {
        $this->authorizeOrFail(
            $this->policies->forChannel($channel)->view($this->actor($request), $channel),
            exception: ActionNotAllowedException::class,
        );

        return $this->actors->resolve(ActorRef::of(self::MEMBER_TYPE, $id));
    }

    /**
     * Resolve a route-bound channel through the service (space-aware read), 404 on
     * absence. The controller never queries Eloquent directly.
     */
    private function resolveChannel(Request $request, string $id): Channel
    {
        $channel = $this->channels->find(id: $id, space: $this->space($request));

        if (! $channel instanceof Channel) {
            throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$id}].");
        }

        return $channel;
    }
}
