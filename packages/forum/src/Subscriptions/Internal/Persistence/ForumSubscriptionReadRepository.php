<?php

declare(strict_types=1);

namespace Chatom\Forum\Subscriptions\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Contracts\ChannelListingScope;
use Chatom\Channels\Data\ChannelReference;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionTarget;
use Chatom\Forum\Subscriptions\Internal\Models\ForumSubscription;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Eloquent\Collection;

/**
 * Read side of the forum subscription store: the subscriber's own subscription list
 * and the single-target lookup. Opens no transactions and performs no mutations. A
 * subscription is a per-viewer object, so every read is scoped to the acting member —
 * a member can only ever read their OWN subscriptions.
 */
final readonly class ForumSubscriptionReadRepository
{
    public function __construct(private ChannelListingScope $channels, private ForumSettings $settings) {}

    /** @return Collection<int, ForumSubscription> */
    public function forViewer(ActorRef $viewer): Collection
    {
        $table = (new ForumSubscription)->getTable();
        $topic = new ForumTopic;
        $topics = $topic->newQuery()->selectRaw('1');
        $grammar = $topics->getQuery()->getGrammar();
        $textType = $topics->getConnection()->getDriverName() === 'mysql' ? 'char' : 'text';
        // target_id is polymorphic text, not a space key. Compare Forum-owned text here and pass a typed topic key to core.
        $topics->whereRaw('cast('.$grammar->wrap($topic->qualifyColumn('channel_id')).' as '.$textType.') = '.$grammar->wrap($table.'.target_id'));
        $this->channels->constrain($topics->getQuery(), SpaceId::from($this->settings->space), $viewer, new ChannelReference($topic->getTable()));
        $query = ForumSubscription::query()->forMember($viewer);
        $query->where(function ($visible) use ($topics): void {
            $visible->where('target_type', '!=', ForumSubscriptionTarget::Topic->value)
                ->orWhere(function ($topic) use ($topics): void {
                    $topic->where('target_type', ForumSubscriptionTarget::Topic->value)->whereExists($topics->toBase());
                });
        });

        return $query->orderByDesc('created_at')->orderByDesc('id')->get();
    }

    /**
     * The member's subscriptions, newest first — the list behind GET
     * /forum/subscriptions. Scoped to the member: a viewer never reads another's rows.
     *
     * @return Collection<int, ForumSubscription>
     */
    public function forMember(ActorRef $memberId): Collection
    {
        /** @var Collection<int, ForumSubscription> $subscriptions */
        $subscriptions = ForumSubscription::query()
            ->forMember($memberId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return $subscriptions;
    }

    /**
     * The single subscription a member holds on a target, or null when absent.
     */
    public function findForTarget(
        ActorRef $memberId,
        ForumSubscriptionTarget $targetType,
        string $targetId,
    ): ?ForumSubscription {
        return ForumSubscription::query()
            ->forTarget($memberId, $targetType, $targetId)
            ->first();
    }
}
