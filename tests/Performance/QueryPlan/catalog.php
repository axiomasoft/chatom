<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Ranking\Internal\Enums\ForumFeedSort;
use Chatom\Forum\Search\Internal\Data\ForumSearchQuery;
use Chatom\Forum\Search\Internal\Enums\ForumSearchSort;
use Chatom\Forum\Search\Internal\Persistence\ForumSearchReadRepository;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Mentions\Internal\Contracts\MentionRepository;
use Chatom\Messages\Models\Message;
use Chatom\Outbox\Internal\OutboxRelay;
use Chatom\Pins\Internal\Contracts\PinRepository;
use Chatom\Reactions\Internal\Contracts\ReactionRepository;
use Chatom\Tests\Fixtures\Performance\PerformanceDataset;
use Chatom\Tests\Performance\QueryPlan\PlanCatalog;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * The query-to-index catalog: one entry per (docs row, index). `probe` calls the real owner and the test explains
 * the SQL it captured. `kind` is `filter` (the index must carry an Index Cond) or `order` (the index must serve the ordering).
 * Every row names a real owner; `mysql` is `natural`, or `skip-small: <reason>` (order rows only). `docs` => false: not a docs row.
 * `seed` (optional) adds the rows the owner needs to have something to find (a matching row, or enough rows for the
 * optimizer to prefer a seek over a scan); it runs before the owner is captured.
 *
 * @return list<array<string, mixed>>
 */

return [
    [
        'row' => 'Channel history by position', 'table' => 'messages', 'index' => 'channel_position_unique', 'kind' => 'order', 'mysql' => 'natural',
        'probe' => fn (PerformanceDataset $d): CursorPaginator => $d->messages()->getHistory(channelId: (string) $d->hotChannel->getKey(), limit: PerformanceDataset::PAGE),
    ],
    [
        'row' => 'Send idempotency', 'table' => 'messages', 'index' => 'channel_sender_client_unique', 'kind' => 'filter', 'leading_column' => 'channel_id', 'mysql' => 'natural',
        // MySQL resolves a unique lookup without a match at optimization time ("no matching row in const table"): give it a match.
        'seed' => fn (PerformanceDataset $d) => Message::query()->whereKey(fakeId('perf-msg-5'))->update(['client_message_id' => 'perf-client-id', 'sender_id' => PerformanceDataset::ACTOR]),
        'probe' => fn (PerformanceDataset $d): ?\Chatom\Messages\Models\Message => $d->messages()->findByClientMessageId(
            channelId: (string) $d->hotChannel->getKey(),
            clientMessageId: 'perf-client-id',
            senderId: ActorRef::of('user', PerformanceDataset::ACTOR),
        ),
    ],
    [
        'row' => 'Channels of a user', 'table' => 'members', 'index' => 'actor_left_at_idx', 'kind' => 'filter', 'leading_column' => 'actor_type', 'mysql' => 'natural',
        'seed' => fn (PerformanceDataset $d) => $d->seedBackground(),
        'probe' => fn (PerformanceDataset $d): CursorPaginator => $d->channels()->paginateForUser(userId: ActorRef::of('user', PerformanceDataset::ACTOR), limit: PerformanceDataset::PAGE),
    ],
    [
        'row' => 'Channel roster', 'table' => 'members', 'index' => 'roster_idx', 'kind' => 'order', 'mysql' => 'skip-small: the roster channel is 80 rows of 160, MySQL prefers the table scan below a few hundred rows',
        'probe' => fn (PerformanceDataset $d): CursorPaginator => $d->channels()->paginateMembers(channelId: (string) $d->rosterChannel->getKey(), limit: PerformanceDataset::PAGE),
    ],
    [
        'row' => 'Channel roster', 'table' => 'members', 'index' => 'channel_actor_unique', 'kind' => 'filter', 'leading_column' => 'channel_id', 'mysql' => 'natural',
        'probe' => fn (PerformanceDataset $d): ?\Chatom\Members\Models\ChannelMember => $d->channels()->memberOf((string) $d->rosterChannel->getKey(), ActorRef::of('user', PerformanceDataset::ACTOR)),
    ],
    [
        'row' => 'Reactions of a message', 'table' => 'reactions', 'index' => 'message_actor_emoji_unique', 'kind' => 'filter', 'leading_column' => 'message_id', 'mysql' => 'natural',
        // The dataset holds one reaction; on a one-row table MySQL scans the covering index. Give the table some weight.
        'seed' => function (PerformanceDataset $d): void {
            $rows = [];

            for ($i = 0; $i < 400; $i++) {
                $rows[] = ['id' => fakeId('plan-reaction-'.$i), 'message_id' => fakeId('perf-msg-'.($i % 100)), 'actor_type' => 'user', 'actor_id' => fakeId('plan-user-'.intdiv($i, 100)), 'emoji' => '👍', 'created_at' => now()];
            }

            DB::table(PlanCatalog::physicalTable('reactions'))->insert($rows);
        },
        'probe' => fn (PerformanceDataset $d) => app(ReactionRepository::class)->ownReactionsForViewer(
            messageIds: Message::query()->where('channel_id', $d->hotChannel->getKey())->orderByDesc('position')->limit(PerformanceDataset::PAGE)->pluck('id')->all(),
            userId: ActorRef::of('user', PerformanceDataset::ACTOR),
        ),
    ],
    [
        'row' => 'Pins of a channel', 'table' => 'pins', 'index' => 'channel_message_unique', 'kind' => 'filter', 'leading_column' => 'channel_id', 'mysql' => 'natural',
        'seed' => fn (PerformanceDataset $d) => $d->seedBackground(),
        'probe' => fn (PerformanceDataset $d) => app(PinRepository::class)->paginateForChannel(channelId: (string) $d->hotChannel->getKey(), limit: PerformanceDataset::PAGE),
    ],
    [
        'row' => 'Mentions of a user', 'table' => 'mentions', 'index' => 'actor_idx', 'kind' => 'filter', 'leading_column' => 'actor_type', 'mysql' => 'natural',
        'probe' => fn (PerformanceDataset $d) => app(MentionRepository::class)->forUser(userId: ActorRef::of('user', PerformanceDataset::ACTOR), limit: PerformanceDataset::PAGE),
    ],
    [
        'row' => 'Outbox rows due', 'table' => 'outbox', 'index' => 'status_available_at_idx', 'kind' => 'filter', 'leading_column' => 'status', 'mysql' => 'natural',
        'seed' => fn (PerformanceDataset $d) => $d->seedBackground(),
        'probe' => fn (): mixed => PlanCatalog::rolledBack(fn () => app(OutboxRelay::class)->process(limit: PerformanceDataset::PAGE)),
    ],
    [
        'row' => 'Deliveries to retry or lease', 'table' => 'webhook_deliveries', 'index' => 'status_next_retry_idx', 'kind' => 'filter', 'leading_column' => 'status', 'mysql' => 'natural',
        'seed' => fn (PerformanceDataset $d) => $d->seedBackground(),
        'probe' => fn (): mixed => PlanCatalog::rolledBack(fn () => Artisan::call('chatom:webhooks:retry', ['--limit' => 1])),
    ],
    [
        'row' => 'Deliveries to retry or lease', 'table' => 'webhook_deliveries', 'index' => 'status_lease_idx', 'kind' => 'filter', 'leading_column' => 'status', 'mysql' => 'natural',
        'seed' => fn (PerformanceDataset $d) => $d->seedBackground(),
        'probe' => fn (): mixed => PlanCatalog::rolledBack(fn () => Artisan::call('chatom:webhooks:retry', ['--limit' => 1])),
    ],
    [
        'row' => 'Attachment staging cleanup', 'table' => 'attachments', 'index' => 'state_created_at_idx', 'kind' => 'filter', 'leading_column' => 'state', 'mysql' => 'natural',
        'seed' => fn (PerformanceDataset $d) => $d->seedBackground(),
        'probe' => fn (): mixed => PlanCatalog::rolledBack(fn () => Artisan::call('chatom:attachments:sweep', ['--minutes' => 60])),
    ],
    [
        'row' => 'Forum hot and top feed', 'table' => 'topics', 'index' => 'hot_key_idx', 'kind' => 'order', 'mysql' => 'skip-small: 40 topics, MySQL sorts them without the index',
        'probe' => fn () => app(ForumTopicReadRepository::class)->list(sort: ForumFeedSort::Hot, limit: PerformanceDataset::PAGE, viewer: ActorRef::of('user', PerformanceDataset::ACTOR)),
    ],
    [
        'row' => 'Forum hot and top feed', 'table' => 'topics', 'index' => 'top_key_idx', 'kind' => 'order', 'mysql' => 'skip-small: 40 topics, MySQL sorts them without the index',
        'probe' => fn () => app(ForumTopicReadRepository::class)->list(sort: ForumFeedSort::Top, limit: PerformanceDataset::PAGE, viewer: ActorRef::of('user', PerformanceDataset::ACTOR)),
    ],
    [
        'row' => 'Forum search within a channel', 'table' => 'search_document', 'index' => 'recent_idx', 'kind' => 'filter', 'leading_column' => 'channel_id', 'mysql' => 'natural',
        'probe' => fn () => app(ForumSearchReadRepository::class)->paginate(
            query: new ForumSearchQuery(term: 'needle', categoryId: null, tagId: null, authorId: null, solved: null, sort: ForumSearchSort::Recent, viewer: ActorRef::of('user', PerformanceDataset::ACTOR), channelIds: [fakeId('perf-forum-ch-0')]),
            cursor: null,
            limit: PerformanceDataset::PAGE,
        ),
    ],
    [
        // Not a docs row: the unread total of a user, previously checked by PostgresPlanTest (QRY-UNREAD, hotspot H3).
        'row' => 'QRY-UNREAD total unread', 'table' => 'messages', 'index' => 'channel_position_unique', 'kind' => 'filter', 'leading_column' => 'channel_id', 'mysql' => 'natural', 'docs' => false,
        'seed' => fn (PerformanceDataset $d) => $d->seedBackground(),
        'probe' => fn (PerformanceDataset $d): int => $d->channels()->totalUnreadForUser(userId: ActorRef::of('user', PerformanceDataset::ACTOR)),
    ],
];
