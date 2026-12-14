<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Actors\Internal\Services\ActorRegistry;
use Chatom\Attachments\Data\AttachmentData;
use Chatom\Attachments\Testing\StagedAttachment;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelView;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Channels\Data\FindChannel;
use Chatom\Channels\Data\QueryChannels;
use Chatom\Channels\Models\Channel;
use Chatom\Chatom;
use Chatom\Documents\Data\ActOnNode;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Members\Data\AddMember;
use Chatom\Members\Data\ChangeMemberRole;
use Chatom\Members\Data\FindMember;
use Chatom\Members\Data\ListMembers;
use Chatom\Members\Data\RemoveMember;
use Chatom\Members\Enums\MemberRole;
use Chatom\Mentions\Data\ListMentions;
use Chatom\Messages\Data\FindMessage;
use Chatom\Messages\Data\MessageHistory;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Data\SendMessage;
use Chatom\Pins\Data\ListPins;
use Chatom\Pins\Data\PinMessage;
use Chatom\Reactions\Data\AddReaction;
use Chatom\Reactions\Data\ReactionSummary;
use Chatom\ReadState\Data\MarkRead;
use Chatom\ReadState\Data\ReadBy;
use Chatom\ReadState\Data\UnreadCount;
use Chatom\Realtime\Data\Heartbeat;
use Chatom\Realtime\Data\OnlineIn;
use Chatom\Realtime\Data\PresenceOf;
use Chatom\Realtime\Data\StartTyping;
use Chatom\Realtime\Data\TypingIn;
use Chatom\Spaces\Data\FindSpace;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Storage\Data\FileReference;
use Chatom\Storage\Enums\MediaKind;
use Chatom\Support\Data\Page;
use Chatom\Testkit\Internal\Actors\TestActor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

final class ApplicationApiActorProvider implements ActorProvider
{
    public function type(): string
    {
        return 'user';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Human;
    }

    public function resolveMany(array $ids): array
    {
        return array_combine($ids, array_map(static fn (string $id): TestActor => new TestActor($id), $ids));
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof TestActor;
    }

    public function fromRequest(Request $request): ?Actor
    {
        return null;
    }
}

beforeEach(function (): void {
    $directory = new ActorRegistry([new ApplicationApiActorProvider]);
    app()->instance(ActorDirectory::class, $directory);
});

/** @return array{0: Chatom, 1: ActorRef, 2: ActorRef, 3: ChannelView} */
function applicationApiWorld(): array
{
    $api = app(Chatom::class);
    $owner = ActorRef::of('user', 'api-owner');
    $member = ActorRef::of('user', 'api-member');
    $channel = $api->channels()->create(new CreateChannel(
        type: 'messaging',
        createdBy: $owner,
        members: [$member],
        name: 'api-contract',
    ));

    return [$api, $owner, $member, $channel];
}

it('exposes space and channel commands and queries through views', function (): void {
    [$api, $owner, , $channel] = applicationApiWorld();
    $default = $api->spaces()->default();
    $foundSpace = $api->spaces()->find(new FindSpace($default->id));
    $foundChannel = $api->channels()->find(new FindChannel($channel->id));
    $page = $api->channels()->query(new QueryChannels(viewer: $owner));

    expect($foundSpace->id->equals($default->id))->toBeTrue()
        ->and($api->spaces()->all())->not->toBeEmpty()
        ->and($foundChannel->id->equals($channel->id))->toBeTrue()
        ->and($page)->toBeInstanceOf(Page::class)
        ->and($page->items)->toHaveCount(1);
});

it('exposes member commands and reports domain errors as ChatomException', function (): void {
    [$api, $owner, , $channel] = applicationApiWorld();
    $newMember = ActorRef::of('user', 'api-new-member');
    $member = $api->members()->add(new AddMember(
        channel: $channel->id,
        member: $newMember,
        role: MemberRole::Member,
        actor: $owner,
    ));

    expect($member->actor->equals($newMember))->toBeTrue();

    $api->members()->add(new AddMember(
        channel: ChannelId::from('missing-channel'),
        member: $newMember,
        actor: $owner,
    ));
})->throws(ChatomException::class);

it('reads members with the revision a role change expects', function (): void {
    [$api, $owner, $member, $channel] = applicationApiWorld();

    $found = $api->members()->find(new FindMember($channel->id, $member));
    expect($found)->not->toBeNull()
        ->and($found->role)->toBe(MemberRole::Member)
        ->and($found->revision)->toBeGreaterThanOrEqual(1);

    $changed = $api->members()->changeRole(new ChangeMemberRole($channel->id, $member, MemberRole::Moderator, $found->revision, actor: $owner));
    expect($changed->role)->toBe(MemberRole::Moderator)
        ->and($changed->revision)->toBe($found->revision + 1)
        ->and($api->members()->find(new FindMember($channel->id, $member))?->revision)->toBe($changed->revision);

    $api->members()->remove(new RemoveMember($channel->id, $member, actor: $owner));
    expect($api->members()->find(new FindMember($channel->id, $member)))->toBeNull()
        ->and($api->members()->find(new FindMember($channel->id, ActorRef::of('user', 'never-joined'))))->toBeNull();
});

it('lists active members page by page', function (): void {
    [$api, $owner, $member, $channel] = applicationApiWorld();
    $third = ActorRef::of('user', 'api-third');
    $api->members()->add(new AddMember($channel->id, $third, actor: $owner));

    $first = $api->members()->list(new ListMembers($channel->id, limit: 2));
    expect($first->items)->toHaveCount(2)
        ->and($first->hasMore())->toBeTrue();

    $second = $api->members()->list(new ListMembers($channel->id, cursor: $first->nextCursor, limit: 2));
    expect($second->items)->toHaveCount(1)
        ->and($second->hasMore())->toBeFalse();

    $actors = array_map(static fn ($view): string => (string) $view->actor, [...$first->items, ...$second->items]);
    expect($actors)->toEqualCanonicalizing([(string) $owner, (string) $member, (string) $third]);
});

it('rejects a member page size outside 1..100', function (int $limit): void {
    new ListMembers(ChannelId::from('any'), limit: $limit);
})->with([0, 101])->throws(ChatomException::class);

it('reports an unknown channel on member reads', function (): void {
    app(Chatom::class)->members()->find(new FindMember(ChannelId::from('missing-channel'), ActorRef::of('user', 'x')));
})->throws(ChatomException::class);

it('exposes message commands and queries without returning models', function (): void {
    [$api, $owner, , $channel] = applicationApiWorld();
    $sent = $api->messages()->send(SendMessage::text($channel->id, $owner, 'hello api'));
    $found = $api->messages()->find(new FindMessage($sent->message->id));
    $history = $api->messages()->history(new MessageHistory($channel->id));

    expect($sent->message->body)->toBe('hello api')
        ->and($found->id->equals($sent->message->id))->toBeTrue()
        ->and($history->items)->toHaveCount(1);
});

it('includes attachment contributions in sent, found, and history message views', function (): void {
    [$api, $owner, , $channel] = applicationApiWorld();
    $actor = app(ActorDirectory::class)->resolve($owner);
    $channelModel = Channel::query()->findOrFail($channel->id->value);
    $attachment = StagedAttachment::forChannel(new AttachmentData(
        type: MediaKind::Image,
        url: 'https://cdn.test/api-image.png',
        sizeBytes: 2048,
        name: 'api-image.png',
        meta: ['width' => 640],
    ), $actor, $channel->id);
    $sent = $api->messages()->send(new SendMessage(
        channel: $channel->id,
        sender: $owner,
        content: MessageDocument::fromPlainText('attachment api'),
        contributions: ['attachments' => [$attachment]],
    ));
    $found = $api->messages()->find(new FindMessage($sent->message->id));
    $api->messages()->send(SendMessage::text($channel->id, $owner, 'without attachment'));
    $attachmentQueries = [];
    DB::listen(function ($query) use (&$attachmentQueries): void {
        if (str_contains($query->sql, 'attachment')) {
            $attachmentQueries[] = $query->sql;
        }
    });
    $history = $api->messages()->history(new MessageHistory($channel->id));
    $expected = [[
        'type' => 'image',
        'url' => 'https://cdn.test/api-image.png',
        'size_bytes' => 2048,
        'name' => 'api-image.png',
        'meta' => ['width' => 640],
        'index' => 0,
    ]];
    $files = static fn (MessageView $view): array => array_map(static fn (FileReference $file): array => $file->toArray(), $view->attachments ?? []);

    expect($files($sent->message))->toBe($expected)
        ->and($files($found))->toBe($expected)
        ->and($files($history->items[1]))->toBe($expected)
        ->and($attachmentQueries)->toHaveCount(1);
});

it('exposes reaction and pin commands with matching queries', function (): void {
    [$api, $owner, $member, $channel] = applicationApiWorld();
    $sent = $api->messages()->send(SendMessage::text($channel->id, $owner, 'react and pin'));
    $api->reactions()->add(new AddReaction($sent->message->id, $member, '👍'));
    $summary = $api->reactions()->summary(new ReactionSummary($sent->message->id, viewer: $member));
    $pin = $api->pins()->pin(new PinMessage($sent->message->id, $owner));
    $pins = $api->pins()->list(new ListPins($channel->id));

    expect($summary)->toHaveCount(1)
        ->and($summary[0]->emoji)->toBe('👍')
        ->and($summary[0]->reactedByViewer)->toBeTrue()
        ->and($pin->message->equals($sent->message->id))->toBeTrue()
        ->and($pins->items)->toHaveCount(1);
});

it('exposes mention and read-state queries with a read command', function (): void {
    [$api, $owner, $member, $channel] = applicationApiWorld();
    $sent = $api->messages()->send(SendMessage::text($channel->id, $owner, 'read me'));
    $mentions = $api->mentions()->list(new ListMentions($member));
    $api->readState()->markRead(new MarkRead($channel->id, $member, $sent->message->id));

    expect($mentions)->toBeInstanceOf(Page::class)
        ->and($mentions->items)->toBe([])
        ->and($api->readState()->unreadCount(new UnreadCount($channel->id, $member)))->toBe(0)
        ->and($api->readState()->readBy(new ReadBy($sent->message->id))[0]->equals($member))->toBeTrue();
});

it('exposes realtime commands and queries with typed actors', function (): void {
    [$api, $owner, , $channel] = applicationApiWorld();
    $api->realtime()->heartbeat(new Heartbeat($owner));
    $api->realtime()->startTyping(new StartTyping($channel->id, $owner));

    expect($api->realtime()->isOnline(new PresenceOf($owner)))->toBeTrue()
        ->and($api->realtime()->typing(new TypingIn($channel->id))[0]->equals($owner))->toBeTrue()
        ->and($api->realtime()->online(new OnlineIn($channel->id))[0]->equals($owner))->toBeTrue();
});

it('maps document action failures to the public Chatom exception hierarchy', function (): void {
    [$api, $owner] = applicationApiWorld();

    $api->documents()->act(new ActOnNode(
        message: MessageId::from('missing-message'),
        instanceId: 'poll-1',
        actionId: 'vote',
        value: 'A',
        actor: $owner,
        space: SpaceId::from('default'),
    ));
})->throws(ChatomException::class);
