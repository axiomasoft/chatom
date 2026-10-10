<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Internal\Data\CreateChannelInput;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Http\Internal\Contract\HistoryCursor;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Models\Message;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const HISTORY_CURSOR_ACTOR = '25f2b827-1f7f-fa7e-5a33-96421f54155f';

beforeEach(function (): void {
    $resolver = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : $this->resolveById($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return new class((string) $id) implements Actor
            {
                public function __construct(private readonly string $id) {}

                public function getChatomId(): string|int
                {
                    return $this->id;
                }

                public function getChatomName(): string
                {
                    return $this->id;
                }

                public function getChatomAvatar(): ?string
                {
                    return null;
                }
            };
        }
    };
    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

/** @return array{0: string, 1: string} channel id and the next_cursor of a one-item page */
function historyCursorFixture(object $test, string $name): array
{
    $channel = app(ChannelService::class)->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', HISTORY_CURSOR_ACTOR),
        name: $name,
    ));
    $id = (string) $channel->getKey();

    foreach (['one', 'two', 'three'] as $body) {
        $test->postJson(
            route('chatom.messages.store', ['channel' => $id]),
            ['body' => $body],
            ['X-Chatom-Actor' => HISTORY_CURSOR_ACTOR],
        )->assertCreated();
    }

    $page = $test->getJson(
        route('chatom.messages.index', ['channel' => $id, 'limit' => 1]),
        ['X-Chatom-Actor' => HISTORY_CURSOR_ACTOR],
    )->assertOk();
    $next = $page->json('meta.next_cursor');
    expect($next)->toBeString();

    return [$id, $next];
}

function historyWithCursor(object $test, string $channel, string $cursor): TestResponse
{
    return $test->getJson(
        route('chatom.messages.index', ['channel' => $channel, 'cursor' => $cursor]),
        ['X-Chatom-Actor' => HISTORY_CURSOR_ACTOR],
    );
}

it('accepts the signed next_cursor echoed back from a history page', function (): void {
    [$channel, $next] = historyCursorFixture($this, 'cursor-a');

    historyWithCursor($this, $channel, $next)->assertOk();
});

it('rejects a raw unsigned Laravel cursor with a 422 problem+json', function (): void {
    [$channel] = historyCursorFixture($this, 'cursor-b');

    $response = historyWithCursor($this, $channel, (new Cursor(['position' => 1]))->encode())->assertStatus(422);

    expect($response->headers->get('Content-Type'))->toContain('application/problem+json')
        ->and($response->json('errors'))->toBe([['pointer' => '#/cursor', 'detail' => 'The cursor is malformed or tampered with.']]);
});

it('rejects a signed cursor issued for another list scope', function (): void {
    [$channel] = historyCursorFixture($this, 'cursor-c');
    $foreign = HistoryCursor::wrap('some-other-scope', (new Cursor(['position' => 1]))->encode());

    $response = historyWithCursor($this, $channel, $foreign)->assertStatus(422);

    expect($response->json('errors'))->toBe([['pointer' => '#/cursor', 'detail' => 'The cursor does not match this list scope.']]);
});

it('rejects a cursor above the maximum encoded size', function (): void {
    [$channel] = historyCursorFixture($this, 'cursor-d');

    $response = historyWithCursor($this, $channel, str_repeat('a', HistoryCursor::MAX_BYTES + 1))->assertStatus(422);

    expect($response->json('errors'))->toBe([['pointer' => '#/cursor', 'detail' => 'The cursor exceeds the maximum encoded size.']]);
});

it('emits links.next and links.prev the API accepts, keeping the query and the signed cursor', function (): void {
    [$channel] = historyCursorFixture($this, 'cursor-links');
    $headers = ['X-Chatom-Actor' => HISTORY_CURSOR_ACTOR];

    $first = $this->getJson(route('chatom.messages.index', ['channel' => $channel, 'limit' => 1]), $headers)->assertOk();
    $nextUrl = $first->json('links.next');
    expect($nextUrl)->toBeString()->toContain('limit=1')
        ->and($first->json('links.prev'))->toBeNull();
    parse_str((string) parse_url($nextUrl, PHP_URL_QUERY), $nextQuery);
    expect($nextQuery['cursor'] ?? null)->toBe($first->json('meta.next_cursor'));

    $second = $this->getJson($nextUrl, $headers)->assertOk();
    expect($second->json('data'))->toHaveCount(1)
        ->and($second->json('data.0.id'))->not->toBe($first->json('data.0.id'));

    $prevUrl = $second->json('links.prev');
    expect($prevUrl)->toBeString();
    $back = $this->getJson($prevUrl, $headers)->assertOk();
    expect($back->json('data.0.id'))->toBe($first->json('data.0.id'));
});

it('walks history forward and back through cursors without gaps or duplicates', function (): void {
    $channel = app(ChannelService::class)->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', HISTORY_CURSOR_ACTOR),
        name: 'cursor-walk',
    ));
    $id = (string) $channel->getKey();
    $bodies = array_map(static fn (int $i): string => 'm'.$i, range(1, 7));

    foreach ($bodies as $body) {
        $this->postJson(route('chatom.messages.store', ['channel' => $id]), ['body' => $body], ['X-Chatom-Actor' => HISTORY_CURSOR_ACTOR])
            ->assertCreated();
    }

    $page = fn (?string $cursor): TestResponse => $this->getJson(
        route('chatom.messages.index', array_filter(['channel' => $id, 'limit' => 2, 'cursor' => $cursor])),
        ['X-Chatom-Actor' => HISTORY_CURSOR_ACTOR],
    )->assertOk();
    $bodiesOf = static fn (TestResponse $response): array => array_column($response->json('data'), 'body');

    $forward = [];
    $pages = [];
    $cursor = null;
    do {
        $response = $page($cursor);
        $pages[] = $response;
        $forward = [...$forward, ...$bodiesOf($response)];
        $cursor = $response->json('meta.next_cursor');
    } while (is_string($cursor));

    expect($forward)->toBe(array_reverse($bodies));

    // Stepping back from the last page must reproduce the page before it exactly.
    $last = $pages[count($pages) - 1];
    $previous = $page($last->json('meta.prev_cursor'));
    expect($bodiesOf($previous))->toBe($bodiesOf($pages[count($pages) - 2]));
});

it('pages through a window thinned by hidden messages in both directions', function (): void {
    $channel = app(ChannelService::class)->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', HISTORY_CURSOR_ACTOR),
        name: 'cursor-sparse',
    ));
    $id = (string) $channel->getKey();

    foreach (range(1, 20) as $i) {
        $this->postJson(route('chatom.messages.store', ['channel' => $id]), ['body' => 'm'.$i], ['X-Chatom-Actor' => HISTORY_CURSOR_ACTOR])
            ->assertCreated();
    }

    // Positions 4..17 leave the stream: with a page size of two the first window (twelve positions) holds no visible
    // row below m18, so the page must come from the unbounded query, forward and back.
    Message::query()->where('channel_id', $id)->whereBetween('position', [4, 17])->update(['status' => MessageStatus::Hidden->value]);

    $page = fn (?string $cursor): TestResponse => $this->getJson(
        route('chatom.messages.index', array_filter(['channel' => $id, 'limit' => 2, 'cursor' => $cursor])),
        ['X-Chatom-Actor' => HISTORY_CURSOR_ACTOR],
    )->assertOk();
    $bodiesOf = static fn (TestResponse $response): array => array_column($response->json('data'), 'body');

    $pages = [$page(null)];
    while (is_string($cursor = $pages[count($pages) - 1]->json('meta.next_cursor'))) {
        $pages[] = $page($cursor);
    }

    expect(array_merge(...array_map($bodiesOf, $pages)))->toBe(['m20', 'm19', 'm18', 'm3', 'm2', 'm1']);

    $back = $page($pages[2]->json('meta.prev_cursor'));
    expect($bodiesOf($back))->toBe($bodiesOf($pages[1]))
        ->and($back->json('meta.prev_cursor'))->toBeString();
});
