<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Contracts\MessageListingPolicy;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Messages\Contracts\MessageListingScope;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Contracts\MessageViewerProjection;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReference;
use Chatom\Messages\Data\MessageReferenceId;
use Chatom\Messages\Data\ViewerMessageHistory;
use Chatom\Messages\Enums\MessageMatch;
use Chatom\Messages\Enums\MessageReadVisibility;
use Chatom\Messages\ViewerProjection;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Fixtures\Composition\PortGrantAuthorizer;
use Chatom\Tests\Fixtures\Composition\PortRows;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('treats null deleted and viewer-withheld accepted pointers as unsolved before owner paging', function (): void {
    $space = SpaceId::from('forum');
    $connection = app(SpaceTransactions::class)->connection($space);
    $tables = app(CompiledSchema::class)->space('forum');
    $channels = [];
    foreach (['null', 'sent', 'hidden', 'deleted'] as $status) {
        $channel = ForumChannel::query()->create([
            'id' => (string) Str::uuid(), 'type' => 'forum_topic', 'created_by_type' => 'user', 'created_by_id' => 'owner',
        ]);
        $channels[$status] = $channel->getKey();
        foreach (['reader' => 'member', 'moderator' => 'moderator'] as $viewer => $role) {
            $connection->table($tables->table('members'))->insert([
                'id' => (string) Str::uuid(), 'channel_id' => $channel->getKey(), 'actor_type' => 'user',
                'actor_id' => $viewer, 'channel_role' => $role, 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $message = $status === 'null' ? null : ForumMessage::query()->create([
            'id' => (string) Str::uuid(), 'channel_id' => $channel->getKey(), 'sender_type' => 'user',
            'sender_id' => 'owner', 'type' => 'regular', 'status' => $status === 'deleted' ? 'sent' : $status, 'body' => 'answer',
        ]);

        if ($status === 'deleted') {
            $message->delete();
        }
        $connection->table($tables->table('topics'))->insert([
            'channel_id' => $channel->getKey(), 'slug' => 'pointer-'.$status, 'accepted_message_id' => $message?->getKey(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    foreach (['reader' => [$channels['sent']], 'moderator' => [$channels['sent'], $channels['hidden']]] as $viewer => $visible) {
        foreach ([MessageMatch::Visible, MessageMatch::NotVisible] as $match) {
            $query = $connection->table($tables->table('topics').' as owned')->orderBy('owned.channel_id')->limit(20);
            app(MessageListingScope::class)->constrain($query, $space, PortRows::viewer($viewer), new MessageReference('owned', 'accepted_message_id', 'channel_id'), $match);
            $expected = $match === MessageMatch::Visible ? $visible : array_values(array_diff($channels, $visible));
            sort($expected, SORT_STRING);
            expect($query->pluck('owned.channel_id')->all())->toBe($expected);
        }
    }
});

it('uses resolved custom moderator grants for history and requires an equivalent cross-channel listing adapter', function (): void {
    $channel = PortRows::channel();
    PortRows::seat($channel);
    PortRows::seat($channel, 'second');
    $sent = PortRows::message($channel, createdAt: '2026-01-01 00:00:01');
    $hidden = PortRows::message($channel, 'hidden', createdAt: '2026-01-01 00:00:02');
    $deleted = PortRows::message($channel);
    $deleted->delete();
    $base = app(Authorizer::class);
    app()->instance(Authorizer::class, new PortGrantAuthorizer($base));
    $space = SpaceId::from('default');
    $channelId = ChannelId::from($channel->getKey());
    $missing = MessageId::from((string) Str::uuid());
    $references = array_map(fn ($message) => new MessageReferenceId($channelId, MessageId::from($message->getKey())), [$sent, $hidden, $deleted]);
    $references[] = new MessageReferenceId($channelId, $missing);
    $outer = fn () => DB::table($hidden->getTable().' as owned');
    DB::enableQueryLog();
    DB::flushQueryLog();
    expect(fn () => app(MessageListingScope::class)->constrain($outer(), $space, PortRows::viewer(), new MessageReference('owned', 'id', 'channel_id')))
        ->toThrow(InvalidConfigurationException::class, 'MESSAGE_LISTING_POLICY_REQUIRED');
    expect(DB::getQueryLog())->toBe([]);
    app()->instance(MessageListingPolicy::class, new class implements MessageListingPolicy
    {
        public function constrain(Builder $coreVisibleMessages, SpaceId $space, ActorRef $viewer): void
        {
            $coreVisibleMessages->whereRaw('? = ?', [$viewer->id, 'reader']);
        }
    });
    foreach (['reader' => true, 'second' => false] as $viewer => $moderator) {
        $actor = PortRows::viewer($viewer);
        $expected = $moderator ? [$hidden->getKey(), $sent->getKey()] : [$sent->getKey()];
        expect(app(Authorizer::class)->can($actor, ChannelAction::DeleteAnyMessage, $channelId, $space))->toBe($moderator);
        $history = app(ViewerMessageReader::class)->history(new ViewerMessageHistory($space, $channelId, $actor));
        expect(array_map(fn ($view) => $view->id->value, $history->items))->toBe($expected);
        $query = $outer()->orderByDesc('owned.position');
        app(MessageListingScope::class)->constrain($query, $space, $actor, new MessageReference('owned', 'id', 'channel_id'));
        expect($query->pluck('owned.id')->all())->toBe($expected)
            ->and(app(ViewerMessageReader::class)->visibilityOf($space, $actor, $references))->toBe([
                $sent->getKey() => MessageReadVisibility::Visible,
                $hidden->getKey() => $moderator ? MessageReadVisibility::Visible : MessageReadVisibility::Withheld,
                $deleted->getKey() => MessageReadVisibility::Deleted,
                $missing->value => MessageReadVisibility::Missing,
            ]);
    }
    $denied = $outer();
    app(MessageListingScope::class)->constrain($denied, $space, PortRows::viewer('outsider'), new MessageReference('owned', 'id', 'channel_id'));
    expect($denied->get())->toBeEmpty()
        ->and(app(ViewerMessageReader::class)->visibilityOf($space, PortRows::viewer('outsider'), $references))
        ->toBe(array_fill_keys([$sent->getKey(), $hidden->getKey(), $deleted->getKey(), $missing->value], MessageReadVisibility::Missing));
});

it('denies an empty moderator listing predicate and permits an explicit allow-all predicate', function (): void {
    $channel = PortRows::channel();
    PortRows::seat($channel);
    PortRows::seat($channel, 'second');
    $sent = PortRows::message($channel);
    $hidden = PortRows::message($channel, 'hidden');
    $deleted = PortRows::message($channel);
    $deleted->delete();
    app()->instance(Authorizer::class, new PortGrantAuthorizer(app(Authorizer::class)));
    app()->instance(MessageListingPolicy::class, new class implements MessageListingPolicy
    {
        public function constrain(Builder $coreVisibleMessages, SpaceId $space, ActorRef $viewer): void {}
    });
    $space = SpaceId::from('default');
    $channelId = ChannelId::from($channel->getKey());
    $missing = MessageId::from((string) Str::uuid());
    $references = array_map(fn ($message) => new MessageReferenceId($channelId, MessageId::from($message->getKey())), [$sent, $hidden, $deleted]);
    $references[] = new MessageReferenceId($channelId, $missing);
    foreach (['reader', 'second'] as $viewer) {
        $query = DB::table($sent->getTable().' as owned');
        app(MessageListingScope::class)->constrain($query, $space, PortRows::viewer($viewer), new MessageReference('owned', 'id', 'channel_id'));
        expect($query->pluck('owned.id')->all())->toBe([$sent->getKey()])
            ->and(app(ViewerMessageReader::class)->visibilityOf($space, PortRows::viewer($viewer), $references))->toBe([
                $sent->getKey() => MessageReadVisibility::Visible,
                $hidden->getKey() => MessageReadVisibility::Withheld,
                $deleted->getKey() => MessageReadVisibility::Deleted,
                $missing->value => MessageReadVisibility::Missing,
            ]);
    }
    app()->instance(MessageListingPolicy::class, new class implements MessageListingPolicy
    {
        public function constrain(Builder $coreVisibleMessages, SpaceId $space, ActorRef $viewer): void
        {
            $coreVisibleMessages->whereRaw('1 = 1');
        }
    });
    $query = DB::table($sent->getTable().' as owned')->orderBy('owned.position');
    app(MessageListingScope::class)->constrain($query, $space, PortRows::viewer(), new MessageReference('owned', 'id', 'channel_id'));
    expect($query->pluck('owned.id')->all())->toBe([$sent->getKey(), $hidden->getKey()])
        ->and(app(ViewerMessageReader::class)->visibilityOf($space, PortRows::viewer(), $references))->toBe([
            $sent->getKey() => MessageReadVisibility::Visible,
            $hidden->getKey() => MessageReadVisibility::Visible,
            $deleted->getKey() => MessageReadVisibility::Deleted,
            $missing->value => MessageReadVisibility::Missing,
        ]);
});

it('matches viewer visibility and its inverse for stream withheld and deleted messages', function (): void {
    $channel = PortRows::channel();
    PortRows::seat($channel);
    PortRows::seat($channel, 'moderator', 'moderator');
    $visible = PortRows::message($channel);
    $hidden = PortRows::message($channel, 'hidden');
    $deleted = PortRows::message($channel);
    $deleted->delete();
    $table = $visible->getTable();
    foreach (['reader' => [$visible->getKey()], 'moderator' => [$visible->getKey(), $hidden->getKey()]] as $viewer => $expected) {
        $query = DB::table($table.' as owned')->orderBy('owned.position');
        app(MessageListingScope::class)->constrain($query, SpaceId::from('default'), PortRows::viewer($viewer), new MessageReference('owned', 'id', 'channel_id'));
        expect($query->pluck('owned.id')->all())->toBe($expected);
        $inverse = DB::table($table.' as owned')->orderBy('owned.position');
        app(MessageListingScope::class)->constrain($inverse, SpaceId::from('default'), PortRows::viewer($viewer), new MessageReference('owned', 'id', 'channel_id'), MessageMatch::NotVisible);
        expect($inverse->pluck('owned.id')->all())->toBe($viewer === 'reader' ? [$hidden->getKey(), $deleted->getKey()] : [$deleted->getKey()]);
    }
    $denied = DB::table($table.' as owned');
    app(MessageListingScope::class)->constrain($denied, SpaceId::from('default'), PortRows::viewer('outsider'), new MessageReference('owned', 'id', 'channel_id'), MessageMatch::NotVisible);
    expect($denied->get())->toBeEmpty();
});

it('projects viewer state through immutable inputs with legacy parity and rejects a false single-channel assertion before SQL', function (): void {
    $channel = PortRows::channel();
    $other = PortRows::channel();
    PortRows::seat($channel);
    $message = PortRows::message($channel);
    $second = PortRows::message($other);
    $space = SpaceId::from('default');
    $snapshots = app(MessageSnapshotReader::class)->findMany($space, [MessageId::from($message->getKey()), MessageId::from($second->getKey())]);
    $actor = app(ActorDirectory::class)->resolve(PortRows::viewer());
    $legacy = app(ViewerProjection::class)->forPage([$message], $actor, 'default', $channel->getKey());
    $projection = app(MessageViewerProjection::class)->forPage($space, PortRows::viewer(), [$snapshots[0]], ChannelId::from($channel->getKey()));
    expect($projection[$message->getKey()]->data)->toBe($legacy[$message->getKey()]);
    DB::enableQueryLog();
    DB::flushQueryLog();
    expect(fn () => app(MessageViewerProjection::class)->forPage($space, PortRows::viewer(), $snapshots, ChannelId::from($channel->getKey())))
        ->toThrow(InvalidArgumentException::class);
    expect(DB::getQueryLog())->toBe([]);
});
