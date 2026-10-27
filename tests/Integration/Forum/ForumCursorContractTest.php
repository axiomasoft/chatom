<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Models\Channel;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Moderation\Internal\Persistence\ForumPostReadRepository;
use Chatom\Forum\Topics\Internal\Http\Controllers\ForumTopicController;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Http\Internal\Contract\HistoryCursor;
use Chatom\Members\Models\ChannelMember;
use Chatom\Tests\Support\Composition\ForumPortFixture;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\ValidationException;

uses(DatabaseMigrations::class);
beforeEach(fn () => ForumPortFixture::configure());

it('traverses fixed feed ties completely for every sort and never places a skipped private key in a cursor', function (): void {
    $ids = [];
    for ($n = 0; $n < 4; $n++) {
        $ids[] = (string) ForumPortFixture::topic('fixed '.$n)->channel_id;
    }
    $private = ForumPortFixture::topic('private');
    ForumMember::query()->where('channel_id', $private->channel_id)->where('actor_id', ForumPortFixture::MEMBER)->update(['left_at' => now()]);
    ForumTopic::query()->update(['created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
    rsort($ids, SORT_STRING);
    foreach (['hot', 'top', 'latest', 'new'] as $sort) {
        $seen = [];
        $cursor = null;
        do {
            $request = ForumPortFixture::request(ForumPortFixture::MEMBER, ['limit' => '1', 'sort' => $sort, ...($cursor === null ? [] : ['cursor' => $cursor])]);
            $result = app(ForumTopicController::class)->index($request)->getData(true);
            $seen = [...$seen, ...array_column($result['data'], 'channel_id')];
            $cursor = $result['meta']['next_cursor'];

            if ($cursor !== null) {
                expect(base64_decode(strtr($cursor, '-_', '+/')))->not->toContain((string) $private->channel_id);
            }
            expect(count($seen))->toBeLessThanOrEqual(4);
        } while ($cursor !== null);
        expect($seen)->toBe($ids);
    }
});

it('rejects history scope reuse across storage and detects a modified signed seek payload', function (): void {
    $topic = ForumPortFixture::topic();
    ForumPortFixture::post($topic, 'second');
    $reads = app(ForumPostReadRepository::class);
    $viewer = ActorRef::of('user', ForumPortFixture::MEMBER);
    $cursor = $reads->history((string) $topic->channel_id, $viewer, limit: 1, space: 'forum')->nextCursor;
    $channel = Channel::query()->create(['id' => $topic->channel_id, 'type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => ForumPortFixture::OWNER]);
    ChannelMember::query()->create(['channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => ForumPortFixture::MEMBER, 'channel_role' => 'member', 'joined_at' => now()]);
    expect(fn () => $reads->history((string) $topic->channel_id, $viewer, $cursor, 1, 'default'))
        ->toThrow(HttpResponseException::class);
    $decoded = base64_decode(strtr($cursor, '-_', '+/'));
    $tampered = rtrim(strtr(base64_encode(str_replace('created_at_desc', 'position_desc', $decoded)), '+/', '-_'), '=');
    expect($tampered)->not->toBe($cursor);
    expect(fn () => $reads->history((string) $topic->channel_id, $viewer, $tampered, 1, 'forum'))
        ->toThrow(HttpResponseException::class);
});

it('issues readable integrity-only feed cursors bound to viewer and filters and rejects legacy unscoped seek keys', function (): void {
    ForumPortFixture::topic('one');
    ForumPortFixture::topic('two');
    $controller = app(ForumTopicController::class);
    $result = $controller->index(ForumPortFixture::request(ForumPortFixture::MEMBER, ['limit' => '1']))->getData(true);
    $cursor = $result['meta']['next_cursor'];
    $decoded = base64_decode(strtr($cursor, '-_', '+/'));
    [, $json] = explode('.', $decoded, 2);
    $payload = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    expect($payload['s'])->toContain(ForumPortFixture::MEMBER)->toContain('criteria');
    $seek = json_decode(base64_decode(strtr($payload['c'], '-_', '+/')), true, flags: JSON_THROW_ON_ERROR);
    expect($seek['channel_id'] ?? $seek[array_key_first(array_filter($seek, static fn ($v, $k) => str_ends_with($k, '.channel_id'), ARRAY_FILTER_USE_BOTH))] ?? null)->toBe($result['data'][0]['channel_id']);
    expect(fn () => $controller->index(ForumPortFixture::request(ForumPortFixture::OWNER, ['cursor' => $cursor, 'limit' => '1'])))
        ->toThrow(HttpResponseException::class);
    expect(fn () => $controller->index(ForumPortFixture::request(ForumPortFixture::MEMBER, ['cursor' => $cursor, 'sort' => 'top'])))
        ->toThrow(HttpResponseException::class);
    $legacy = HistoryCursor::wrap('forum-topics:forum:index', $payload['c']);
    expect(fn () => $controller->index(ForumPortFixture::request(ForumPortFixture::MEMBER, ['cursor' => $legacy])))
        ->toThrow(ValidationException::class, 'CURSOR_SCOPE_UPGRADE');
});
