<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Channels\Data\UpdateChannel;
use Chatom\Channels\Events\ChannelCreated;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Internal\Http\Resources\ChannelResource;
use Chatom\Channels\Internal\Views\ChannelViewMapper;
use Chatom\Chatom;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Errors\Exceptions\InvalidCommandException;
use Chatom\Http\Resources\CursorResourceCollection;
use Chatom\Mentions\Internal\Http\Resources\MentionResource;
use Chatom\Mentions\Internal\Views\MentionViewMapper;
use Chatom\Mentions\Models\Mention;
use Chatom\Messages\Data\FindMessages;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Events\MessageSent;
use Chatom\Messages\Http\Resources\MessageResource;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Pins\Data\PinMessage;
use Chatom\Pins\Data\PinView;
use Chatom\Pins\Internal\Http\Resources\PinResource;
use Chatom\Pins\Internal\Views\PinViewMapper;
use Chatom\Pins\Models\Pin;
use Chatom\Reactions\Data\AddReaction;
use Chatom\Reactions\Events\ReactionAdded;
use Chatom\Reactions\Internal\Http\Resources\ReactionResource;
use Chatom\Reactions\Internal\Views\ReactionEntryViewMapper;
use Chatom\Reactions\Models\Reaction;
use Chatom\Spaces\Internal\SpaceRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

/** @return array{Chatom, ActorRef, ChannelId, MessageId} */
function viewWireWorld(): array
{
    $api = app(Chatom::class);
    $actor = ActorRef::of('user', '00000000-0000-7000-8000-000000000001');
    $channel = $api->channels()->create(new CreateChannel(type: 'messaging', createdBy: $actor));
    $message = $api->messages()->send(SendMessage::text($channel->id, $actor, 'wire view'));

    return [$api, $actor, $channel->id, $message->message->id];
}

it('keeps message event snapshots immutable and serializes raw nullable summary values without reads', function (): void {
    Event::fake([MessageSent::class]);
    [$api, $actor, $channel, $id] = viewWireWorld();
    $message = app(MessageRepository::class)->find($id->value);
    $space = app(SpaceRegistry::class)->get('default');

    Event::assertDispatched(MessageSent::class, function (MessageSent $event) use ($message): bool {
        $message->body = 'changed after dispatch';

        return $event->message->body === 'wire view' && $event->space->value === 'default';
    });

    foreach ([null, [], ['👍' => 1], ['👍' => ['count' => 1, 'me' => false]]] as $summary) {
        $message->reaction_summary = $summary;
        $view = app(MessageViewMapper::class)->map($message, $space);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $payload = MessageResource::make($view)->response(Request::create('/'))->getData(true)['data'];
        expect($payload['reaction_summary'])->toBe($summary)
            ->and($payload['extra_data'])->toBeNull()
            ->and(DB::getQueryLog())->toBe([]);
        DB::disableQueryLog();
    }
});

it('preserves persisted array-object extra data in events and wire snapshots', function (): void {
    Event::fake([ChannelCreated::class, MessageSent::class]);
    $api = app(Chatom::class);
    $actor = ActorRef::of('user', '00000000-0000-7000-8000-000000000001');
    $extra = ['label' => 'release', 'nested' => ['count' => 2, 'items' => [], 'optional' => null]];
    $channelView = $api->channels()->create(new CreateChannel(type: 'messaging', createdBy: $actor, extraData: $extra));
    $messageView = $api->messages()->send(new SendMessage(
        channel: $channelView->id, sender: $actor, content: MessageDocument::fromPlainText('extra data'), extraData: $extra,
    ))->message;
    expect($channelView->extraData)->toBe($extra)->and($messageView->extraData)->toBe($extra);
    Event::assertDispatched(ChannelCreated::class, fn (ChannelCreated $event): bool => $event->channel->extraData === $extra);
    Event::assertDispatched(MessageSent::class, fn (MessageSent $event): bool => $event->message->extraData === $extra);

    $channel = app(ChannelRepository::class)->find($channelView->id->value);
    $message = app(MessageRepository::class)->find($messageView->id->value);
    $space = app(SpaceRegistry::class)->get('default');
    foreach ([null, [], $extra] as $value) {
        foreach ([$channel, $message] as $model) {
            $model->extra_data = $value;
            $model->save();
            $model->refresh();

            if ($value !== null) {
                expect($model->extra_data)->toBeInstanceOf(ArrayObject::class);
            }
        }
        $channelSnapshot = app(ChannelViewMapper::class)->map($channel, $space);
        $messageSnapshot = app(MessageViewMapper::class)->map($message, $space);

        if ($value !== null) {
            $channel->extra_data['changed'] = true;
            $message->extra_data['changed'] = true;
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $channelWire = ChannelResource::make($channelSnapshot)->response()->getData(true)['data'];
        $messageWire = MessageResource::make($messageSnapshot)->response()->getData(true)['data'];
        expect($channelWire['extra_data'])->toBe($value)
            ->and($messageWire['extra_data'])->toBe($value)
            ->and(DB::getQueryLog())->toBe([]);
        DB::disableQueryLog();
    }
});

it('round-trips typed channel settings and extra data through detached update snapshots', function (): void {
    $api = app(Chatom::class);
    $actor = ActorRef::of('user', '00000000-0000-7000-8000-000000000001');
    $nested = ['enabled' => true, 'items' => [1, null, 'initial']];
    $settings = ['private' => false, 'nested' => &$nested];
    $extra = ['label' => 'initial', 'nested' => &$nested];
    $create = new CreateChannel(type: 'messaging', createdBy: $actor, settings: $settings, extraData: $extra);
    $nested['enabled'] = false;
    $created = $api->channels()->create($create);

    expect($created->settings)->toBeSameJson($create->settings)
        ->and($created->extraData)->toBeSameJson($create->extraData)
        ->and($created->settings['nested']['enabled'])->toBeTrue();

    $changed = ['enabled' => false, 'items' => [null, 2, 'updated']];
    $update = new UpdateChannel(channel: $created->id, actor: $actor, expectedRevision: $created->revision,
        settings: ['private' => false, 'nested' => &$changed], extraData: ['label' => 'updated', 'nested' => &$changed]);
    $changed['enabled'] = true;
    $updated = $api->channels()->update($update);
    $wire = ChannelResource::make($updated)->response()->getData(true)['data'];

    expect($updated->settings)->toBeSameJson($update->settings)
        ->and($updated->extraData)->toBeSameJson($update->extraData)
        ->and($updated->settings['nested']['enabled'])->toBeFalse()
        ->and($wire['settings'])->toBeSameJson($update->settings)
        ->and($wire['extra_data'])->toBeSameJson($update->extraData)
        ->and($created->extraData['label'])->toBe('initial');
});

it('keeps pin and mention row identities and omits unloaded nested messages', function (): void {
    [$api, $actor, $channel, $id] = viewWireWorld();
    $pinView = $api->pins()->pin(new PinMessage(message: $id, actor: $actor));
    $pin = Pin::query()->findOrFail($pinView->id);
    $bare = PinResource::make(app(PinViewMapper::class)->map($pin))->response()->getData(true)['data'];
    expect($bare['id'])->toBe($pinView->id)->not->toBe($id->value)
        ->and($bare)->not->toHaveKey('message');
    $pin->load('message');
    $nested = PinResource::make(app(PinViewMapper::class)->map($pin))->response()->getData(true)['data'];
    expect($nested['message']['id'])->toBe($id->value)
        ->and($nested['message'])->not->toHaveKey('attachments');

    $mention = Mention::query()->create(['message_id' => $id->value, 'actor_type' => 'user', 'actor_id' => $actor->id]);
    $bareView = app(MentionViewMapper::class)->map($mention);
    expect($mention->relationLoaded('message'))->toBeFalse();
    DB::enableQueryLog();
    DB::flushQueryLog();
    $bareMention = MentionResource::make($bareView)->response()->getData(true)['data'];
    expect($bareMention)->not->toHaveKey('message')
        ->and(DB::getQueryLog())->toBe([]);
    DB::disableQueryLog();
    $mention->load('message');
    $view = app(MentionViewMapper::class)->map($mention);
    $payload = MentionResource::make($view)->response()->getData(true)['data'];
    expect($payload['id'])->toBe((string) $mention->getKey())->not->toBe($id->value)
        ->and($payload['message']['id'])->toBe($id->value);
});

it('distinguishes reaction rows from aggregates and preserves the event identity', function (): void {
    Event::fake([ReactionAdded::class]);
    [$api, $actor, $channel, $id] = viewWireWorld();
    $api->reactions()->add(new AddReaction(message: $id, actor: $actor, emoji: '👍'));
    $reaction = Reaction::query()->firstOrFail();
    $view = app(ReactionEntryViewMapper::class)->map($reaction);
    $wire = ReactionResource::make($view)->response()->getData(true)['data'];
    expect(array_keys($wire))->toBe(['id', 'message_id', 'reactor', 'emoji', 'created_at'])
        ->and($wire['id'])->toBe((string) $reaction->getKey())
        ->and($wire['message_id'])->toBe($id->value);
    Event::assertDispatched(ReactionAdded::class, fn (ReactionAdded $event): bool => $event->reactionId === $wire['id']
        && $event->message->value === $id->value && $event->actor->id === $actor->id && $event->emoji === '👍');
});

it('reads a bounded message batch in request order with one message and contribution query', function (): void {
    [$api, $actor, $channel, $first] = viewWireWorld();
    $second = $api->messages()->send(SendMessage::text($channel, $actor, 'second'))->message->id;
    DB::enableQueryLog();
    DB::flushQueryLog();
    $views = $api->messages()->findMany(new FindMessages(messages: [$second, MessageId::from('00000000-0000-7000-8000-000000000999'), $first, $second]));
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect(array_map(fn ($view): string => $view->id->value, $views))->toBe([$second->value, $first->value])
        ->and(array_filter($queries, fn (array $query): bool => str_contains(str_replace(['"', '`'], '', $query['query']), 'from chatom_messages')))->toHaveCount(1)
        ->and(array_filter($queries, fn (array $query): bool => str_contains(str_replace(['"', '`'], '', $query['query']), 'from chatom_attachments')))->toHaveCount(1)
        ->and($api->messages()->findMany(new FindMessages(messages: [])))->toBe([]);
    expect(fn () => new FindMessages(messages: array_fill(0, 1001, $first)))->toThrow(InvalidCommandException::class);
});

it('preserves primitive forward and backward cursor coordinates when projecting pin rows', function (): void {
    $actor = ActorRef::of('user', 'owner');
    foreach ([null, new Cursor(['pinned_at' => '2026-09-27 00:00:00', 'id' => 'anchor'], false)] as $cursor) {
        $source = new CursorPaginator([
            ['id' => 'pin-1', 'pinned_at' => '2026-09-27 00:00:01'],
            ['id' => 'pin-2', 'pinned_at' => '2026-09-27 00:00:02'],
            ['id' => 'pin-3', 'pinned_at' => '2026-09-27 00:00:03'],
        ], 2, $cursor, ['parameters' => ['pinned_at', 'id'], 'path' => '/pins']);
        $expectedNext = $source->nextCursor()?->encode();
        $expectedPrevious = $source->previousCursor()?->encode();
        $views = array_map(fn (array $row): PinView => new PinView(
            id: $row['id'], channel: ChannelId::from('channel'), message: MessageId::from('message'),
            pinnedBy: $actor, pinnedAt: new DateTimeImmutable($row['pinned_at']),
        ), $source->items());
        $payload = CursorResourceCollection::project($source, PinResource::class, $views)->response()->getData(true);
        expect($payload['meta']['next_cursor'])->toBe($expectedNext)
            ->and($payload['meta']['prev_cursor'])->toBe($expectedPrevious)
            ->and(array_column($payload['data'], 'id'))->toBe(array_column($source->items(), 'id'));
    }
});
