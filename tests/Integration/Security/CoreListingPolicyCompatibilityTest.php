<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Internal\Http\Middleware\ResolveChatomUser;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Policies\ChannelPolicy;
use Chatom\Channels\Contracts\ChannelListingScope;
use Chatom\Channels\Data\ChannelReference;
use Chatom\Channels\Internal\Http\Controllers\ChannelController;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Http\Internal\Contract\HistoryCursor;
use Chatom\Mentions\Internal\Http\Controllers\MentionController;
use Chatom\Mentions\Models\Mention;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Fixtures\Composition\PortRows;
use Chatom\Tests\Fixtures\Composition\PublicListingPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function corePortRequest(string $actor = 'reader', array $query = []): Request
{
    $request = Request::create('/api/chatom/channels', 'GET', $query);
    $request->attributes->set(ResolveChatomUser::ATTRIBUTE, app(ActorDirectory::class)->resolve(PortRows::viewer($actor)));

    return $request;
}

function corePortMention(Channel $channel): void
{
    $message = PortRows::message($channel);
    Mention::query()->create(['message_id' => $message->getKey(), 'actor_type' => 'user', 'actor_id' => 'reader', 'created_at' => now()]);
}

it('keeps default channel and mention pages private and applies host adapters before paging', function (): void {
    $private = PortRows::channel();
    $public = PortRows::channel('public');
    $denied = PortRows::channel('denied');
    PortRows::seat($private);
    PortRows::seat($denied);
    foreach ([$private, $public, $denied] as $channel) {
        corePortMention($channel);
    }
    $request = corePortRequest();
    $channels = app(ChannelController::class)->index($request)->toResponse($request)->getData(true);
    $mentions = app(MentionController::class)->index($request)->toResponse($request)->getData(true);
    expect(array_column($channels['data'], 'id'))->toHaveCount(2)->not->toContain($public->getKey())
        ->and($mentions['data'])->toHaveCount(2);
    app()->bind(ChannelPolicy::class, PublicListingPolicy::class);
    $request = corePortRequest(query: ['limit' => 1]);
    $channels = app(ChannelController::class)->index($request)->toResponse($request)->getData(true);
    $mentions = app(MentionController::class)->index($request)->toResponse($request)->getData(true);
    expect(array_column($channels['data'], 'id'))->toBe([$public->getKey()])
        ->and($mentions['data'])->toHaveCount(1);
    $moderator = corePortRequest('moderator');
    $all = app(ChannelController::class)->index($moderator)->toResponse($moderator)->getData(true);
    expect(array_column($all['data'], 'id'))->toContain($private->getKey(), $public->getKey())->not->toContain($denied->getKey());
});

it('fails both existing endpoint listings before broad SQL when an override lacks its adapter', function (): void {
    app()->bind(ChannelPolicy::class, fn () => new readonly class(app(Authorizer::class), app(ActorDirectory::class)) extends ChannelPolicy
    {
        public function view(Actor $actor, Channel $channel): bool
        {
            return true;
        }
    });
    $request = corePortRequest();
    foreach ([ChannelController::class, MentionController::class] as $controller) {
        DB::enableQueryLog();
        DB::flushQueryLog();
        expect(fn () => app($controller)->index($request))->toThrow(function (InvalidConfigurationException $error): void {
            expect($error->errorCode())->toBe('invalid_configuration')->and($error->getMessage())->toContain('CHANNEL_LISTING_POLICY_REQUIRED');
        });
        expect(DB::getQueryLog())->toBe([]);
    }
});

it('binds seek cursors to the viewer and filters using only the returned visible key and rejects incomplete legacy scope', function (): void {
    app()->bind(ChannelPolicy::class, PublicListingPolicy::class);
    PortRows::channel('public');
    PortRows::channel('public');
    $hidden = PortRows::channel('denied');
    $request = corePortRequest(query: ['limit' => 1]);
    $response = app(ChannelController::class)->index($request)->toResponse($request)->getData(true);
    $cursor = $response['meta']['next_cursor'];
    $envelope = base64_decode(strtr($cursor, '-_', '+/'), true);
    [, $payload] = explode('.', $envelope, 2);
    $body = json_decode($payload, true, 64, JSON_THROW_ON_ERROR);
    $seek = Cursor::fromEncoded($body['c']);
    expect($seek->parameter('id'))->toBe($response['data'][0]['id'])
        ->and($payload)->not->toContain($hidden->getKey());
    foreach ([corePortRequest('another', ['cursor' => $cursor]), corePortRequest(query: ['type' => 'forum_topic', 'cursor' => $cursor])] as $foreign) {
        expect(fn () => app(ChannelController::class)->index($foreign))->toThrow(HttpResponseException::class);
    }
    $legacy = HistoryCursor::wrap('channels:default:reader', $body['c']);
    expect(fn () => app(ChannelController::class)->index(corePortRequest(query: ['cursor' => $legacy])))
        ->toThrow(function (HttpResponseException $error): void {
            expect($error->getResponse()->getContent())->toContain('CURSOR_SCOPE_UPGRADE');
        });
});

it('keeps large-membership predicate queries bounded and excludes skipped rows from seek keys', function (): void {
    $space = app(SpaceDefinitions::class)->default();
    $channelTable = $space->table('channels');
    $memberTable = $space->table('members');
    $channels = [];
    $members = [];
    for ($n = 0; $n < 10000; $n++) {
        $id = (string) Str::uuid();
        $channels[] = ['id' => $id, 'type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => 'owner', 'last_message_at' => now(), 'created_at' => now(), 'updated_at' => now()];
        $members[] = ['id' => (string) Str::uuid(), 'channel_id' => $id, 'actor_type' => 'user', 'actor_id' => 'reader', 'channel_role' => 'member', 'joined_at' => now()];
    }
    foreach (array_chunk($channels, 200) as $chunk) {
        DB::table($channelTable)->insert($chunk);
    }
    foreach (array_chunk($members, 200) as $chunk) {
        DB::table($memberTable)->insert($chunk);
    }
    foreach ([1, 20] as $limit) {
        $query = DB::table($channelTable.' as owned')->orderBy('owned.id')->limit($limit);
        DB::enableQueryLog();
        DB::flushQueryLog();
        app(ChannelListingScope::class)->constrain($query, SpaceId::from('default'), PortRows::viewer(), new ChannelReference('owned', 'id'));
        expect($query->get())->toHaveCount($limit)->and(DB::getQueryLog())->toHaveCount(1)
            ->and(count($query->getBindings()))->toBe(2);
    }
});
