<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Internal\Enums\MembershipTransitionCode;
use Chatom\Members\Models\ChannelMember;
use Chatom\Mentions\Internal\Contracts\MentionRepository;
use Chatom\Mentions\Internal\Services\MentionService;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Internal\Data\RecoveryRequest;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Internal\Services\RecoveryService;
use Chatom\Pins\Internal\Services\PinService;
use Chatom\ReadState\Internal\Services\ReadReceiptService;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\PackageTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once PackageTestCase::supportFile('RecoveryFixtures.php');

uses(RefreshDatabase::class);

it('keeps a self deletion private across history and authoritative recovery without changing the shared revision', function (): void {
    $sender = recoveryActor('self-sender');
    $reader = recoveryActor('self-reader');
    $channel = recoveryChannel(['self-sender', 'self-reader']);
    $service = app(MessageService::class);
    $input = new SendMessageInput((string) $channel->getKey(), $sender, 'still shared', clientMessageId: 'self-hide-replay');
    $message = $service->send($input);
    $service->delete($message, $sender, DeleteScope::SelfOnly, 1);
    $service->delete($message, $sender, DeleteScope::SelfOnly, 1);

    expect($message->fresh()->body)->toBe('still shared')
        ->and($message->fresh()->revision)->toBe(1)
        ->and($message->fresh()->deleted_at)->toBeNull()
        ->and($service->history($channel, viewer: $sender)->items())->toBe([])
        ->and($service->history($channel, viewer: $reader)->items())->toHaveCount(1);
    $replay = $service->send($input);
    expect($replay->body)->toBeNull()->and($replay->content)->toBeNull();

    $mine = app(RecoveryService::class)->snapshot(recoveryContext($sender, (string) $channel->getKey()), new RecoveryRequest((string) $channel->getKey()));
    $theirs = app(RecoveryService::class)->snapshot(recoveryContext($reader, (string) $channel->getKey()), new RecoveryRequest((string) $channel->getKey()));
    expect($mine['messages'][0]['visible'])->toBeFalse()
        ->and($mine['messages'][0]['body'])->toBeNull()
        ->and($mine['messages'][0]['nodes'])->toBe([])
        ->and($mine['messages'][0]['viewer_state'])->toBeNull()
        ->and($theirs['messages'][0]['visible'])->toBeTrue()
        ->and($theirs['messages'][0]['body'])->toBe('still shared');

    $service->delete($message, $sender, DeleteScope::Everyone, 1);
    expect($service->history($channel, viewer: $reader)->items())->toBe([])
        ->and($message->fresh()->deleted_at)->not->toBeNull();
});

it('omits a moderator self-hidden message from pins mentions and private unread counts', function (): void {
    $sender = recoveryActor('hidden-author');
    $moderator = recoveryActor('hidden-moderator');
    $channel = recoveryChannel(['hidden-author', 'hidden-moderator']);
    ChannelMember::query()->where('actor_id', 'hidden-moderator')->update(['channel_role' => MemberRole::Moderator]);
    $service = app(MessageService::class);
    $message = $service->send(new SendMessageInput((string) $channel->getKey(), $sender, 'private tombstone'));
    app(PinService::class)->pin($message, $moderator);
    app(MentionRepository::class)->storeForMessage((string) $message->getKey(), [ActorRef::of('user', 'hidden-moderator')]);
    expect(app(ReadReceiptService::class)->unreadCount($channel, $moderator))->toBe(1);
    $service->delete($message, $moderator, DeleteScope::SelfOnly, 1);
    expect(app(PinService::class)->pinsFor($channel, viewer: $moderator)->items())->toBe([])
        ->and(app(PinService::class)->pinsFor($channel, viewer: $sender)->items())->toHaveCount(1)
        ->and(app(MentionService::class)->forActor($moderator)->items())->toBe([])
        ->and(app(ReadReceiptService::class)->unreadCount($channel, $moderator))->toBe(0)
        ->and(app(ChannelRepository::class)->totalUnreadForUser(ActorRef::of('user', 'hidden-moderator')))->toBe(0);
});

it('rejects a role update captured before a member left and rejoined', function (): void {
    $channel = recoveryChannel(['old-seat']);
    $repo = app(ChannelRepository::class);
    $outcome = app(SpaceTransactions::class)->run(SpaceId::from('default'), function () use ($repo, $channel) {
        $locked = $repo->lockMembershipTransition((string) $channel->getKey(), ActorRef::of('user', 'old-seat'));
        $repo->transitionMembershipRemove($locked);
        $repo->transitionMembershipAdd($locked, MemberRole::Member);

        return $repo->transitionMembershipRole($locked, MemberRole::Moderator, 1);
    });
    expect($outcome->code)->toBe(MembershipTransitionCode::StaleRevision);
});

it('mutes indefinitely until a distinct unmute operation clears the mute', function (): void {
    $actor = recoveryActor('mute-owner');
    $channel = recoveryChannel(['mute-owner']);
    ChannelMember::query()->where('channel_id', $channel->getKey())->update(['channel_role' => MemberRole::Owner]);
    $service = app(ChannelService::class);
    $muted = $service->mute($channel, $actor);
    expect(app(SenderAuthorization::class)->isMuted($muted))->toBeTrue();
    $unmuted = $service->unmute($channel, $actor);
    expect(app(SenderAuthorization::class)->isMuted($unmuted))->toBeFalse();
});

it('opens a direct channel whose members can actually send messages', function (): void {
    $a = recoveryActor('direct-a');
    $b = recoveryActor('direct-b');
    $channel = app(ChannelService::class)->direct($a, $b);
    $message = app(MessageService::class)->send(new SendMessageInput((string) $channel->getKey(), $a, 'hello'));
    expect($channel->type)->toBe('direct')->and($message->body)->toBe('hello');
});

it('excludes soft deleted channels from the total unread badge', function (): void {
    $sender = recoveryActor('badge-sender');
    $channel = recoveryChannel(['badge-sender', 'badge-reader']);
    app(MessageService::class)->send(new SendMessageInput((string) $channel->getKey(), $sender, 'unread'));
    $repo = app(ChannelRepository::class);
    expect($repo->totalUnreadForUser(ActorRef::of('user', 'badge-reader')))->toBe(1);
    $channel->delete();
    expect($repo->totalUnreadForUser(ActorRef::of('user', 'badge-reader')))->toBe(0);
});

it('materializes aliases from their owner table overrides even when a chained alias is registered first', function (): void {
    $outer = new class extends ChatSpaceProvider
    {
        public function space(Space $space): Space
        {
            return $space->id('outer-alias')->aliasOf('inner-alias');
        }
    };
    $inner = new class extends ChatSpaceProvider
    {
        public function space(Space $space): Space
        {
            return $space->id('inner-alias')->aliasOf('default');
        }
    };
    ChatomConfig::override(['chatom.table_names.channels' => 'review_owner_channels',
        'chatom.spaces' => [$outer::class, $inner::class]]);
    $registry = app(SpaceRegistry::class);
    expect($registry->get('outer-alias')->table('channels'))->toBe('review_owner_channels')
        ->and($registry->get('inner-alias')->table('channels'))->toBe('review_owner_channels');
});

it('inherits all owner tables when an alias explicitly repeats only the three identity tables', function (): void {
    $owner = new class extends ChatSpaceProvider
    {
        public function space(Space $space): Space
        {
            return $space->id('table-owner')->tablePrefix('review_owner');
        }
    };
    $alias = new class extends ChatSpaceProvider
    {
        public function space(Space $space): Space
        {
            return $space->id('table-alias')->aliasOf('table-owner')->tables([
                'channels' => 'review_owner_channels', 'members' => 'review_owner_members', 'messages' => 'review_owner_messages',
            ]);
        }
    };
    ChatomConfig::override(['chatom.spaces' => [$alias::class, $owner::class]]);
    expect(app(SpaceRegistry::class)->get('table-alias')->table('message_hides'))->toBe('review_owner_message_hides');
});
