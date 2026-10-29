<?php

declare(strict_types=1);

namespace Chatom\Tests\Integration\Contracts;

use Acme\EchoBot\EchoBotServiceProvider;
use Acme\EchoBot\Tests\Support\EchoFixture;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Http\Internal\Contract\EventContractFiles;
use Chatom\Members\Contracts\Members;
use Chatom\Members\Data\AddMember;
use Chatom\Members\Data\ChangeMemberRole;
use Chatom\Members\Data\RemoveMember;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\SendMessage;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Reactions\Contracts\Reactions;
use Chatom\Reactions\Data\AddReaction;
use Chatom\Reactions\Data\RemoveReaction;
use Chatom\ReadState\Contracts\ReadState;
use Chatom\ReadState\Data\MarkRead;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Testkit\ContractSchema;
use Chatom\Testkit\DriverTesting;
use Chatom\Testkit\PackageTestCase;
use Chatom\Tests\Golden\Support\GoldenBroadcastDriver;
use Chatom\Tests\TestCase;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\Test;

final class ActorEventConformanceTest extends TestCase
{
    use EchoFixture;

    protected function chatomProviders(): array
    {
        return [...parent::chatomProviders(), EchoBotServiceProvider::class];
    }

    protected function defineDatabaseMigrations(): void
    {
        // EchoBot contributes a default-space step; migrate provider baselines before generated additions.
        PackageTestCase::defineDatabaseMigrations();
    }

    #[Test]
    public function overlapping_human_and_agent_ids_emit_distinct_typed_identity_and_origin(): void
    {
        [$human, $bot] = $this->createActors();
        Bus::fake();
        $broadcast = new GoldenBroadcastDriver;
        ChatomConfig::set('chatom.drivers.broadcast', 'conformance');
        DriverTesting::register($this->app, 'broadcast', 'conformance', fn () => $broadcast);
        $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => $human->type, 'created_by_id' => $human->id]);
        foreach ([$human, $bot] as $actor) {
            ChannelMember::query()->create(['channel_id' => $channel->getKey(), 'actor_type' => $actor->type, 'actor_id' => $actor->id, 'channel_role' => 'member', 'joined_at' => now()]);
            $this->app->make(Messages::class)->send(SendMessage::text(ChannelId::from($channel->getKey()), $actor, 'Hello'));
        }
        $events = $broadcast->events['chatom.message.created'];
        self::assertCount(2, $events);
        foreach ($events as $index => $payload) {
            $actor = $index === 0 ? $human : $bot;
            self::assertSame((string) $actor, $payload['chatomactor']);
            self::assertSame($index === 0 ? 'human' : 'agent', $payload['chatomorigin']);
            $expectedSender = get_object_vars($actor);
            $actualSender = $payload['data']['sender'];
            ksort($expectedSender);
            ksort($actualSender);
            self::assertSame($expectedSender, $actualSender);
            ContractSchema::assertFile(EventContractFiles::schema('envelope'), $payload);
            ContractSchema::assertFile(EventContractFiles::schema('message.created'), $payload['data']);
            ContractSchema::assertNoUndeclared(EventContractFiles::schema('message.created'), $payload['data']);
        }
    }

    #[Test]
    public function overlapping_actor_ids_keep_all_membership_read_and_reaction_facts_and_deliveries(): void
    {
        [$human, $bot, $owner] = $this->createActors();
        Bus::fake();
        $broadcast = new GoldenBroadcastDriver;
        ChatomConfig::set('chatom.drivers.broadcast', 'conformance');
        DriverTesting::register($this->app, 'broadcast', 'conformance', fn () => $broadcast);
        $families = ['member.added', 'member.removed', 'member.role_changed', 'message.read', 'reaction.removed'];
        WebhookEndpoint::query()->create([
            'space' => 'default', 'url' => 'https://events.test/hook', 'events' => $families,
            'signing_secret' => 'whsec_nK8Gu0Q2zb+iCvkSGmJrwQk8T1SzHA+pN5V4VhNTRbY=', 'is_active' => true, 'delivery_scope' => 'storage',
            'revision' => 1, 'secret_version' => 1,
        ]);
        $channel = $this->app->make(Channels::class)->create(new CreateChannel(type: 'messaging', createdBy: $owner, members: [$human, $bot]));
        $members = $this->app->make(Members::class);
        $message = $this->app->make(Messages::class)->send(SendMessage::text($channel->id, $owner, 'Read and react'))->message;
        foreach ([$human, $bot] as $actor) {
            $members->changeRole(new ChangeMemberRole($channel->id, $actor, MemberRole::Moderator, expectedRevision: 1, actor: $owner));
            $this->app->make(ReadState::class)->markRead(new MarkRead($channel->id, $actor, $message->id));
            $this->app->make(Reactions::class)->add(new AddReaction($message->id, $actor, '👍'));
            $this->app->make(Reactions::class)->remove(new RemoveReaction($message->id, $actor, '👍'));
            $members->remove(new RemoveMember($channel->id, $actor, actor: $owner));
            $members->add(new AddMember($channel->id, $actor, actor: $owner));
        }
        $space = $this->app->make(SpaceDefinitions::class)->get($channel->space);
        $this->app->make(DeliveryRelay::class)->processSpace($space->spaceId(), 100, allOrigins: true);
        self::assertCount(2, $broadcast->events['chatom.viewer.read']);
        $rows = $this->app->make(SpaceTransactions::class)->connection($space->spaceId())->table($space->table('outbox'))->whereIn('event', $families)->get();
        self::assertCount(13, $rows);
        self::assertCount(13, WebhookDelivery::query()->whereIn('event', $families)->get());
        foreach ($families as $family) {
            $ids = $rows->where('event', $family)->pluck('event_id')->all();
            self::assertCount($family === 'member.added' ? 5 : 2, $ids);
            self::assertSame($ids, array_values(array_unique($ids)));
            $delivered = WebhookDelivery::query()->where('event', $family)->pluck('event_id')->all();
            self::assertEqualsCanonicalizing($ids, $delivered);

            if (! in_array($family, ['member.role_changed', 'message.read'], true)) {
                self::assertEqualsCanonicalizing($ids, array_column($broadcast->events['chatom.'.$family], 'id'));
            }
            foreach ($ids as $id) {
                self::assertLessThanOrEqual(64, strlen($id));
            }
        }
        $bootstrapped = array_slice($broadcast->events['chatom.member.added'], 0, 3);
        self::assertEqualsCanonicalizing(['bot:2', 'user:1', 'bot:1'], array_map(static fn (array $event): string => $event['data']['member']['type'].':'.$event['data']['member']['id'], $bootstrapped));
    }
}
