<?php

declare(strict_types=1);

namespace Chatom\Forum\Subscriptions\Internal\Http\Controllers;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Http\Concerns\ResolvesForumSpace;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Services\ForumOperations;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Subscriptions\Internal\Data\DeleteSubscriptionCommand;
use Chatom\Forum\Subscriptions\Internal\Data\SetSubscriptionCommand;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionTarget;
use Chatom\Forum\Subscriptions\Internal\Http\Requests\DeleteSubscriptionRequest;
use Chatom\Forum\Subscriptions\Internal\Http\Requests\SetSubscriptionRequest;
use Chatom\Forum\Subscriptions\Internal\Http\Resources\ForumSubscriptionResource;
use Chatom\Forum\Subscriptions\Internal\Models\ForumSubscription;
use Chatom\Forum\Subscriptions\Internal\Persistence\ForumSubscriptionReadRepository;
use Chatom\Http\Concerns\ResolvesChatomHttp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as HttpController;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Thin HTTP entry for forum subscriptions (watch levels). Writes go through operations —
 * forum.set-subscription (create/update, POST + PUT) and forum.delete-subscription
 * (DELETE), each its own transactional boundary — reads through the
 * ForumSubscriptionReadRepository. A subscription is a per-viewer object, so there is
 * no cross-member authorization gate here beyond the acting-Actor resolution (the
 * chatom.user middleware 401s a no-actor request); the forum.set-subscription operation validates
 * target EXISTENCE and, for a topic, channel membership (422 / not-a-member). Every
 * read/write is scoped to the acting member — a member only ever touches their OWN
 * subscriptions. No Eloquent calls live here.
 */
final class ForumSubscriptionController extends HttpController
{
    use ResolvesChatomHttp, ResolvesForumSpace {
        ResolvesForumSpace::space insteadof ResolvesChatomHttp;
    }

    public function __construct(
        private readonly ForumOperations $operations,
        private readonly ForumSubscriptionReadRepository $subscriptions,
    ) {}

    /**
     * The acting viewer's own subscriptions (read), newest first. Scoped to the
     * member — a viewer never lists another's subscriptions.
     */
    public function index(Request $request): JsonResponse
    {
        $subscriptions = $this->subscriptions->forMember(
            resolve(ActorDirectory::class)->refOf($this->actor($request)),
        );
        $visible = $this->viewableTopics($request, $subscriptions);

        // A topic subscription stays on record, but a topic the member may no longer open is not listed.
        return ForumSubscriptionResource::collection($subscriptions->filter(
            static fn (ForumSubscription $subscription): bool => $subscription->target_type !== ForumSubscriptionTarget::Topic
                || in_array(StoredValue::string($subscription->target_id), $visible, true),
        )->values())->response();
    }

    /**
     * The subscribed topic channels the member may view (viewableChannelIds() narrowed to them).
     *
     * @param  Collection<int, ForumSubscription>  $subscriptions
     * @return list<string>
     */
    private function viewableTopics(Request $request, Collection $subscriptions): array
    {
        $topics = $subscriptions
            ->filter(static fn (ForumSubscription $subscription): bool => $subscription->target_type === ForumSubscriptionTarget::Topic)
            ->map(static fn (ForumSubscription $subscription): string => StoredValue::string($subscription->target_id))
            ->unique()->values()->all();

        if ($topics === []) {
            return [];
        }

        $viewable = $this->viewableChannelIds($request);

        if (is_array($viewable)) {
            return array_values(array_intersect($topics, $viewable));
        }

        $channel = new ForumChannel;

        return array_values(array_map(
            static fn (mixed $id): string => StoredValue::string($id),
            $channel->newQuery()->whereKey($topics)->whereIn($channel->getQualifiedKeyName(), $viewable)->pluck($channel->getKeyName())->all(),
        ));
    }

    /**
     * Create or update the acting viewer's subscription on a target (write). An
     * idempotent upsert keyed on the unique (member, target_type, target_id) triple:
     * POST creates, PUT switches the level — both land here. The forum.set-subscription
     * operation validates the target exists (422) and, for a topic, channel membership. Returns the resulting
     * subscription (201 on create, 200 on update).
     */
    public function store(SetSubscriptionRequest $request): JsonResponse
    {
        $existed = $this->subscriptions->findForTarget(
            memberId: resolve(ActorDirectory::class)->refOf($this->actor($request)),
            targetType: $request->targetType(),
            targetId: $request->targetId(),
        ) instanceof ForumSubscription;

        $subscriber = $this->actor($request);

        $subscription = $this->operations->runFor(ForumSubscription::class, ForumPlugin::SET_SUBSCRIPTION, $subscriber, new SetSubscriptionCommand(
            subscriber: $subscriber,
            targetType: $request->targetType(),
            targetId: $request->targetId(),
            level: $request->level(),
        ));

        return ForumSubscriptionResource::make($subscription)
            ->response()
            ->setStatusCode($existed ? HttpResponse::HTTP_OK : HttpResponse::HTTP_CREATED);
    }

    /**
     * Delete the acting viewer's subscription on a target (write). Idempotent: removing
     * an absent subscription still returns 204. Scoped to the member — a viewer only
     * removes their own row.
     */
    public function destroy(DeleteSubscriptionRequest $request): JsonResponse
    {
        $subscriber = $this->actor($request);

        $this->operations->run(ForumPlugin::DELETE_SUBSCRIPTION, $subscriber, new DeleteSubscriptionCommand(
            subscriber: $subscriber,
            targetType: $request->targetType(),
            targetId: $request->targetId(),
        ));

        return new JsonResponse(status: HttpResponse::HTTP_NO_CONTENT);
    }
}
