<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Http\Controllers;

use Chatom\Actors\Internal\Http\Resolvers\IdChatable;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Authorization\Policies\SpacePolicyResolver;
use Chatom\Channels\Data\CreateChannelData;
use Chatom\Channels\Data\QueryChannelsData;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Internal\Http\Requests\ChannelRevisionRequest;
use Chatom\Channels\Internal\Http\Requests\CreateChannelRequest;
use Chatom\Channels\Internal\Http\Requests\UpdateChannelRequest;
use Chatom\Channels\Internal\Http\Resources\ChannelResource;
use Chatom\Channels\Models\Channel;
use Chatom\Chatom;
use Chatom\Configuration\Config;
use Chatom\Http\Controllers\Controller;
use Chatom\Http\Resources\CursorResourceCollection;
use Chatom\Members\Internal\Http\Requests\AddMemberRequest;
use Chatom\Members\Internal\Http\Resources\MemberResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Thin HTTP entry for channels: reads go through ChannelService (and its
 * repository), writes through ChannelService, authorization through the space's
 * channel policy (SpacePolicyResolver), and every response is a Resource. No
 * Eloquent calls live here.
 */
final class ChannelController extends Controller
{
    public function __construct(
        private readonly Chatom $chatom,
        private readonly SpacePolicyResolver $policies,
    ) {}

    /**
     * Cursor-paginated channels the actor belongs to (read).
     */
    public function index(Request $request): CursorResourceCollection
    {
        $channels = $this->chatom->channels()->query(
            actor: $this->actor($request),
            criteria: new QueryChannelsData(
                type: is_string($request->input('type')) ? $request->input('type') : null,
                space: $this->space($request),
                includeArchived: $request->boolean('include_archived'),
                cursor: $this->cursor($request, $this->listScope($request, 'channels', (string) $this->actor($request)->getChatomId())),
                limit: $this->paginationLimit($request) ?? Config::paginationDefault(),
            ),
        );

        return ChannelResource::collection($channels);
    }

    /**
     * Create a channel with the actor as Owner (write).
     */
    public function store(CreateChannelRequest $request): JsonResponse
    {
        $channel = $this->chatom->channels()->create(new CreateChannelData(
            type: (string) $request->validated('type'),
            createdBy: $this->actor($request)->getChatomId(),
            space: $this->space($request),
            name: is_string($request->validated('name')) ? $request->validated('name') : null,
            memberIds: $request->memberIds(),
            extraData: $request->extraDataPayload(),
            settings: $request->settingsPayload(),
        ));

        return ChannelResource::make($channel)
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

        return ChannelResource::make($model);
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

        $updated = $this->chatom->channels()->update(
            channel: $model,
            attributes: $request->channelAttributes(),
            actor: $this->actor($request),
            expectedRevision: $request->expectedRevision(),
        );

        return ChannelResource::make($updated);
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

        $this->chatom->channels()->delete($model, $this->actor($request), $request->expectedRevision());

        return response()->noContent();
    }

    /**
     * Add a member to a channel (write, addMember-authorized).
     */
    public function storeMember(AddMemberRequest $request, string $channel): JsonResponse
    {
        $model = $this->resolveChannel($request, $channel);

        $this->authorizeOrFail(
            $this->policies->forChannel($model)->addMember(
                caller: $this->actor($request),
                channel: $model,
                target: new IdChatable($request->targetUserId()),
            ),
            exception: ActionNotAllowedException::class,
        );

        $member = $this->chatom->channels()->addMember(
            channel: $model,
            actor: new IdChatable($request->targetUserId()),
            role: $request->role(),
            caller: $this->actor($request),
        );

        return MemberResource::make($member)
            ->response()
            ->setStatusCode(HttpResponse::HTTP_CREATED);
    }

    /**
     * Remove a member from a channel (write, removeMember-authorized).
     */
    public function destroyMember(Request $request, string $channel, string $member): Response
    {
        $model = $this->resolveChannel($request, $channel);

        $this->authorizeOrFail(
            $this->policies->forChannel($model)->removeMember(
                caller: $this->actor($request),
                channel: $model,
                target: new IdChatable($member),
            ),
            exception: ActionNotAllowedException::class,
        );

        $this->chatom->channels()->removeMember(
            channel: $model,
            actor: new IdChatable($member),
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

        return ChannelResource::make($this->chatom->channels()->archive($model, $this->actor($request), $request->expectedRevision()));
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

        return ChannelResource::make($this->chatom->channels()->unarchive($model, $this->actor($request), $request->expectedRevision()));
    }

    /**
     * Resolve a route-bound channel through the service (space-aware read), 404 on
     * absence. The controller never queries Eloquent directly.
     */
    private function resolveChannel(Request $request, string $id): Channel
    {
        $channel = $this->chatom->channels()->find(id: $id, space: $this->space($request));

        if (! $channel instanceof Channel) {
            throw new ChannelNotFoundException("Unknown chatom channel [{$id}].");
        }

        return $channel;
    }
}
