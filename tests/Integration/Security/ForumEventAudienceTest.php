<?php

declare(strict_types=1);

namespace Chatom\Tests\Events;

use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Broadcasting\Internal\Services\RealtimeOutboxFanout;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Events\Contracts\EventEnvelopeFactory;
use Chatom\Events\Contracts\IntegrationEventHandler;
use Chatom\Events\Enums\EventRecipientPolicy;
use Chatom\Events\EventDelivery;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Events\EventSubscription;
use Chatom\Events\Exceptions\UnknownEventException;
use Chatom\Events\Internal\EventAuthorization;
use Chatom\Events\Internal\EventSchema;
use Chatom\Events\Internal\IntegrationSubscriptionDelivery;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Internal\Services\ForumOperations;
use Chatom\Forum\Subscriptions\Internal\Data\DeleteSubscriptionCommand;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionTarget;
use Chatom\Forum\Subscriptions\Internal\Models\ForumSubscription;
use Chatom\Forum\Tests\Support\ForumEventTestCase;
use Chatom\Forum\Topics\Internal\Data\AcceptAnswerCommand;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\EditMessage;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Outbox\Data\DeliveryId;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Outbox\Enums\DeliveryOutcome;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Plugins\Plugins;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\DriverTesting;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Webhooks\Internal\Services\PayloadAudience;
use Chatom\Webhooks\Internal\Services\SharedIntegrationPayload;
use Chatom\Webhooks\Internal\Services\WebhookFanout;
use Closure;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

final class ForumAudienceHandler implements IntegrationEventHandler
{
    public static array $received = [];

    public static ?Closure $afterSend = null;

    public function deliver(EventDelivery $event): DeliveryResult
    {
        self::$received[$event->envelope['type']][] = $event;

        if (self::$afterSend !== null) {
            (self::$afterSend)($event);
        }

        return DeliveryResult::succeeded();
    }
}

final class ForumAudiencePlugin implements ChatomExtension, ExtensionPlugin
{
    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('acme.audience');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        foreach ([
            'channel' => [['topic.created', 'answer.accepted', 'vote.changed', 'post.hidden', 'post.restored'], EventRecipientPolicy::Channel],
            'moderators' => [['flag.created', 'flag.resolved'], EventRecipientPolicy::Moderators],
            'actor' => [['subscription.changed', 'subscription.deleted', 'read.advanced'], EventRecipientPolicy::Actor],
        ] as $key => [$families, $policy]) {
            $registrar->eventSubscription(new EventSubscription('acme.audience.'.$key,
                array_map(static fn ($family): string => 'chatom.forum.'.$family, $families),
                ForumAudienceHandler::class, $policy));
        }
    }
}

final class ForumEventAudienceTest extends ForumEventTestCase
{
    public function test_durable_broadcast_cancels_stale_body_and_emits_a_distinct_metadata_tombstone(): void
    {
        $this->prepare('vote.changed');
        $sent = new stdClass;
        $sent->envelopes = [];
        DriverTesting::register(app(), 'broadcast', 'privacy-spy', static fn () => new class($sent) implements BroadcastDriver
        {
            public function __construct(private object $sent) {}

            public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void
            {
                $this->sent->envelopes[] = $payload;
            }

            public function toUser(ActorRef $actor, string $event, array $payload): void {}

            public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void {}
        });
        ChatomConfig::set('chatom.drivers.broadcast', 'privacy-spy');
        $connection = app(SpaceTransactions::class)->connection(SpaceId::from('forum'));
        $connection->beginTransaction();
        $message = $this->message();
        app(Messages::class)->edit(new EditMessage($message->id,
            ActorRef::of('user', $this->owner->getChatomId()), MessageDocument::fromPlainText('obsolete private body'),
            $message->revision, SpaceId::from('forum')));
        $delivery = $this->rows('outbox_deliveries')->where('consumer_key', 'core.broadcast')->first();
        $canonical = $delivery->payload;
        $this->perform('post.hidden');
        expect($sent->envelopes)->toBe([]);
        $connection->commit();
        $this->relay();
        $old = $this->rows('outbox_deliveries')->where('delivery_id', $delivery->delivery_id)->first();
        expect($old->status)->toBe('cancelled')->and($old->payload)->toBe($canonical)
            ->and($sent->envelopes)->toHaveCount(1)
            ->and($sent->envelopes[0]['type'])->toBe('chatom.message.hidden')
            ->and($sent->envelopes[0]['id'])->not->toBe(json_decode($canonical, true)['envelope']['id'])
            ->and(array_keys($sent->envelopes[0]['data']))->toEqualCanonicalizing(['id', 'channel_id', 'status'])
            ->and(json_encode($sent->envelopes))->not->toContain('obsolete private body')->not->toContain('private note');
        // Explicit subscriptions remain necessary for the separate versioned Forum families.
        expect($sent->envelopes[0]['type'])->not->toBe('chatom.forum.post.hidden');
        ConformanceProofControl::verify('tests/Integration/Security/ForumEventAudienceTest.php::test_durable_broadcast_cancels_stale_body_and_emits_a_distinct_metadata_tombstone', 'forum-event-audience/v1', [
            'stale_status' => $old->status, 'wire_type' => $sent->envelopes[0]['type'],
            'data_fields' => collect(array_keys($sent->envelopes[0]['data']))->sort()->values()->all(), 'payload_unchanged' => $old->payload === $canonical,
            'outcome' => $old->status === 'cancelled' ? 'rejected' : 'accepted', 'diagnostic' => $old->status,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        ForumAudienceHandler::$received = [];
        ForumAudienceHandler::$afterSend = null;
    }

    private function subscribe(): void
    {
        ChatomConfig::resetFixtures(app());
        Plugins::add(app(), ForumAudiencePlugin::class);
    }

    private function relay(): void
    {
        app(DeliveryRelay::class)->processSpace(SpaceId::from('forum'), 50);
    }

    private function recipients(string $name): array
    {
        return array_map(static fn ($event): string => (string) $event->recipient, ForumAudienceHandler::$received['chatom.forum.'.$name] ?? []);
    }

    public function test_subscriber_absence_keeps_restricted_facts_durable_without_claiming_a_transport(): void
    {
        $this->prepare('flag.resolved');
        $this->perform('flag.resolved');
        $this->perform('subscription.changed');
        $this->perform('subscription.deleted');
        $this->perform('read.advanced');
        foreach (['flag.created', 'flag.resolved', 'subscription.changed', 'subscription.deleted', 'read.advanced'] as $family) {
            expect($this->facts($family))->toHaveCount(1);
        }
        expect($this->rows('outbox_deliveries')->where('consumer_key', '!=', 'core.audit')->count())->toBe(0);
        $audits = $this->rows('outbox_deliveries')->where('consumer_key', 'core.audit')->get();
        expect($audits)->toHaveCount(2)->and($audits->pluck('status')->unique()->all())->toBe(['pending']);
        $payloads = $audits->map(static fn ($row): array => json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR));
        expect($payloads->pluck('event_id')->all())->toEqualCanonicalizing([
            $this->facts('flag.created')[0]['id'], $this->facts('flag.resolved')[0]['id'],
        ])->and($payloads->pluck('record.target.status')->all())->toEqualCanonicalizing(['open', 'resolved']);
    }

    public function test_explicit_actor_subscriber_selects_only_the_originating_canonical_actor(): void
    {
        $this->subscribe();
        $this->prepare('read.advanced');
        $this->perform('subscription.changed');
        $this->perform('subscription.deleted');
        $this->perform('read.advanced');
        $this->relay();
        foreach (['subscription.changed', 'subscription.deleted', 'read.advanced'] as $family) {
            expect($this->recipients($family))->toBe(['user:'.$this->member->getChatomId()]);
            $wire = ForumAudienceHandler::$received['chatom.forum.'.$family][0]->envelope;
            expect(json_encode($wire))->not->toContain('Chatom\\')->not->toContain('__integration');
        }
        $row = $this->rows()->where('event', 'chatom.forum.read.advanced')->first();
        $metadata = json_decode($row->payload, true)['__integration'];
        $authorization = app(EventAuthorization::class);
        expect($authorization->recipient(SpaceId::from('forum'), $metadata, ActorRef::of('user', $this->owner->getChatomId())))->toBeFalse()
            ->and($authorization->recipient(SpaceId::from('forum'), $metadata, ActorRef::of('bot', $this->member->getChatomId())))->toBeFalse()
            ->and($authorization->recipient(SpaceId::from('default'), $metadata, ActorRef::of('user', $this->member->getChatomId())))->toBeFalse();
    }

    public static function privateWatermarkRevocations(): array
    {
        return ['departed member' => ['left'], 'deleted topic channel' => ['deleted']];
    }

    #[DataProvider('privateWatermarkRevocations')]
    public function test_actor_membership_revocation_cancels_an_undelivered_private_watermark(string $state): void
    {
        $this->subscribe();
        $this->prepare('read.advanced');
        $this->perform('read.advanced');
        $row = $this->rows()->where('event', 'chatom.forum.read.advanced')->sole();
        $metadata = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR)['__integration'];
        $actor = ActorRef::of('user', $this->member->getChatomId());
        $authorization = app(EventAuthorization::class);
        expect($metadata['channel_id'])->toBe((string) $this->topic->channel_id)
            ->and($authorization->recipient(SpaceId::from('forum'), $metadata, $actor))->toBeTrue();

        if ($state === 'left') {
            ForumMember::query()->where('channel_id', $this->topic->channel_id)->where('actor_id', $this->member->getChatomId())->update(['left_at' => now()]);
        } else {
            $this->rows('channels')->where('id', $this->topic->channel_id)->delete();
        }

        expect($authorization->recipient(SpaceId::from('forum'), $metadata, $actor))->toBeFalse();
        $this->relay();
        expect($this->recipients('read.advanced'))->toBe([])
            ->and($this->rows('outbox_deliveries')->where('consumer_key', 'acme.audience.actor')->value('status'))->toBe('cancelled');
    }

    public static function subscriptionDeletionStates(): array
    {
        return ['active member' => ['active'], 'departed member' => ['left'], 'deleted topic channel' => ['deleted']];
    }

    #[DataProvider('subscriptionDeletionStates')]
    public function test_own_subscription_deletion_records_and_delivers_after_leaving_or_target_deletion(string $state): void
    {
        $this->subscribe();
        $this->prepare('subscription.deleted');
        $target = (string) $this->topic->channel_id;
        $subscription = ForumSubscription::query()->sole();
        $command = new DeleteSubscriptionCommand($this->member, ForumSubscriptionTarget::Topic, $target);

        if ($state === 'left') {
            ForumMember::query()->where('channel_id', $target)->where('actor_id', $this->member->getChatomId())->update(['left_at' => now()]);
        } elseif ($state === 'deleted') {
            $this->rows('channels')->where('id', $target)->delete();
        }
        expect(ForumSubscription::query()->whereKey($subscription->getKey())->exists())->toBeTrue();
        expect(fn () => app(ForumOperations::class)->run(ForumPlugin::DELETE_SUBSCRIPTION, $this->owner, $command))
            ->toThrow(ActionNotAllowedException::class)
            ->and(ForumSubscription::query()->whereKey($subscription->getKey())->exists())->toBeTrue()
            ->and($this->facts('subscription.deleted'))->toBe([]);

        app(ForumOperations::class)->run(ForumPlugin::DELETE_SUBSCRIPTION, $this->member, $command);
        $facts = $this->facts('subscription.deleted');
        expect(ForumSubscription::query()->whereKey($subscription->getKey())->exists())->toBeFalse()
            ->and($facts)->toHaveCount(1)
            ->and($facts[0]['data'])->toBeSameJson(['subscription_id' => (string) $subscription->getKey(), 'target_type' => 'topic', 'target_id' => $target]);
        app(ForumOperations::class)->run(ForumPlugin::DELETE_SUBSCRIPTION, $this->member, $command);
        expect($this->facts('subscription.deleted'))->toBe($facts);

        $row = $this->rows()->where('event', 'chatom.forum.subscription.deleted')->sole();
        $metadata = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR)['__integration'];
        $actor = ActorRef::of('user', $this->member->getChatomId());
        $authorization = app(EventAuthorization::class);
        expect($metadata['channel_id'])->toBeNull()
            ->and($authorization->recipient(SpaceId::from('forum'), $metadata, $actor))->toBeTrue()
            ->and($authorization->recipient(SpaceId::from('forum'), $metadata, ActorRef::of('user', $this->owner->getChatomId())))->toBeFalse()
            ->and($authorization->recipient(SpaceId::from('forum'), $metadata, ActorRef::of('bot', $this->member->getChatomId())))->toBeFalse()
            ->and($authorization->recipient(SpaceId::from('default'), $metadata, $actor))->toBeFalse()
            ->and($authorization->recipient(SpaceId::from('forum'), [...$metadata, 'tenant' => 'foreign'], $actor))->toBeFalse();

        $this->relay();
        expect($this->recipients('subscription.deleted'))->toBe(['user:'.$this->member->getChatomId()])
            ->and($this->recipients('subscription.changed'))->toBe(['user:'.$this->member->getChatomId()])
            ->and(ForumAudienceHandler::$received['chatom.forum.subscription.deleted'][0]->eventId->value)->toBe($facts[0]['id'])
            ->and($this->rows('outbox_deliveries')->where('source_event_id', $facts[0]['id'])->value('status'))->toBe('succeeded');
    }

    public function test_moderators_are_selected_by_current_grants_and_rechecked_between_sends(): void
    {
        $this->subscribe();
        $this->prepare('flag.created');
        $this->perform('flag.created');
        ForumMember::query()->where('channel_id', $this->topic->channel_id)->where('actor_id', $this->member->getChatomId())->update(['channel_role' => 'moderator']);
        ForumAudienceHandler::$afterSend = function (EventDelivery $event): void {
            if ($event->envelope['type'] === 'chatom.forum.flag.created') {
                ForumMember::query()->where('channel_id', $this->topic->channel_id)->where('actor_id', $this->member->getChatomId())->update(['channel_role' => 'member']);
            }
        };
        $this->relay();
        expect($this->recipients('flag.created'))->toBe(['user:'.$this->owner->getChatomId()]);
        $roles = array_map(fn ($recipient): string => $recipient === 'user:'.$this->owner->getChatomId() ? 'current-owner' : 'revoked-moderator', $this->recipients('flag.created'));
        ConformanceProofControl::verify('tests/Integration/Security/ForumEventAudienceTest.php::test_moderators_are_selected_by_current_grants_and_rechecked_between_sends', 'forum-event-audience/v1', [
            'recipient_roles' => $roles,
            'outcome' => ! in_array('user:'.$this->member->getChatomId(), $this->recipients('flag.created'), true) ? 'rejected' : 'accepted',
            'diagnostic' => implode(',', $roles),
        ]);
    }

    public function test_revoke_and_new_grant_after_commit_do_not_reuse_a_stale_moderator_list(): void
    {
        $this->subscribe();
        $this->prepare('flag.created');
        $this->perform('flag.created');
        ForumMember::query()->where('channel_id', $this->topic->channel_id)->where('actor_id', $this->owner->getChatomId())->update(['channel_role' => 'member']);
        ForumMember::query()->where('channel_id', $this->topic->channel_id)->where('actor_id', $this->member->getChatomId())->update(['channel_role' => 'moderator']);
        $this->relay();
        expect($this->recipients('flag.created'))->toBe(['user:'.$this->member->getChatomId()]);
    }

    public function test_scope_or_tenant_mismatch_cannot_route_a_restricted_fact(): void
    {
        $this->subscribe();
        $this->prepare('flag.created');
        $this->perform('flag.created');
        $row = $this->rows('outbox_deliveries')->where('consumer_key', 'acme.audience.moderators')->first();
        $payload = json_decode($row->payload, true);
        foreach (['space', 'tenant'] as $field) {
            $changed = $payload;
            $changed['event']['__integration'][$field] = 'foreign';
            $delivery = new DeliveryRecord(DeliveryId::from($row->delivery_id), DeliverySource::event($row->source_event_id),
                $row->source_event_id, SpaceId::from('forum'), $row->consumer_key, $row->destination_key, 1, 1, $changed, []);
            expect(app(IntegrationSubscriptionDelivery::class)->deliver($delivery)->outcome)->toBe(DeliveryOutcome::Cancelled)
                ->and($this->recipients('flag.created'))->toBe([]);
        }
    }

    public function test_process_facts_are_refused_by_generic_broadcast_webhooks_and_shared_envelopes(): void
    {
        $this->prepare('flag.created');
        $this->perform('flag.created');
        $family = app(EventFamilyRegistry::class)->requireWire('chatom.forum.flag.created');
        $event = $this->facts('flag.created')[0];
        $space = app(SpaceDefinitions::class)->get(SpaceId::from('forum'));
        $record = new OutboxRecord($event['id'], $family->wireKey, $event['data'], (string) $this->topic->channel_id);
        expect(app(RealtimeOutboxFanout::class)->consume($space, $record))->toBeFalse()
            ->and(app(WebhookFanout::class)->consume($space, $record))->toBeFalse()
            ->and(fn () => app(PayloadAudience::class)->project($family, $event['data'], null))->toThrow(LogicException::class)
            ->and(fn () => app(EventEnvelopeFactory::class)->wrap($family->wireKey, (string) Str::uuid7(), $event['data'], 'forum', null))->toThrow(UnknownEventException::class);
        foreach (['viewer.read', 'presence.changed'] as $wire) {
            expect(fn () => app(PayloadAudience::class)->project(app(EventFamilyRegistry::class)->requireWire($wire), [], null))->toThrow(LogicException::class);
        }
        ConformanceProofControl::verify('tests/Integration/Security/ForumEventAudienceTest.php::test_process_facts_are_refused_by_generic_broadcast_webhooks_and_shared_envelopes', 'forum-event-audience/v1', [
            'broadcast' => app(RealtimeOutboxFanout::class)->consume($space, $record),
            'webhooks' => app(WebhookFanout::class)->consume($space, $record),
            ...ConformanceProofControl::exceptions([
                'process_projection' => fn () => app(PayloadAudience::class)->project($family, $event['data'], null),
                'shared_envelope' => fn () => app(EventEnvelopeFactory::class)->wrap($family->wireKey, (string) Str::uuid7(), $event['data'], 'forum', null),
                'viewer_projection' => fn () => app(PayloadAudience::class)->project(app(EventFamilyRegistry::class)->requireWire('viewer.read'), [], null),
                'presence_projection' => fn () => app(PayloadAudience::class)->project(app(EventFamilyRegistry::class)->requireWire('presence.changed'), [], null),
            ]),
        ]);
    }

    public function test_published_schema_rejects_wrong_version_unknown_fields_and_invalid_aggregate_types(): void
    {
        $this->prepare('vote.changed');
        $this->perform('vote.changed');
        $family = app(EventFamilyRegistry::class)->requireWire('chatom.forum.vote.changed');
        $schema = file_get_contents(dirname(__DIR__, 3).'/packages/forum/resources/contracts/events/'.$family->schema.'.json');
        $data = $this->facts('vote.changed')[0]['data'];
        EventSchema::validate($schema, $data);
        expect(fn () => EventSchema::compile(str_replace(':1"', ':2"', $schema), $family))
            ->toThrow(InvalidArgumentException::class, 'INTEGRATION_EVENT_SCHEMA_INVALID')
            ->and(fn () => EventSchema::validate($schema, [...$data, 'score' => '1']))
            ->toThrow(InvalidArgumentException::class, 'INTEGRATION_EVENT_PAYLOAD_INVALID')
            ->and(fn () => EventSchema::validate($schema, [...$data, 'my_vote' => 1]))
            ->toThrow(InvalidArgumentException::class, 'INTEGRATION_EVENT_PAYLOAD_INVALID');
        ConformanceProofControl::rejections('tests/Integration/Security/ForumEventAudienceTest.php::test_published_schema_rejects_wrong_version_unknown_fields_and_invalid_aggregate_types', 'forum-event-audience/v1', [
            'version' => fn () => EventSchema::compile(str_replace(':1"', ':2"', $schema), $family),
            'aggregate_type' => fn () => EventSchema::validate($schema, [...$data, 'score' => '1']),
            'private_field' => fn () => EventSchema::validate($schema, [...$data, 'my_vote' => 1]),
        ]);
    }

    public function test_shared_aggregate_delivery_cancels_after_hide_but_tombstone_has_a_distinct_identity(): void
    {
        $this->subscribe();
        $this->prepare('vote.changed');
        $this->perform('vote.changed');
        $this->perform('post.hidden');
        $vote = $this->facts('vote.changed')[0];
        $hide = $this->facts('post.hidden')[0];
        $this->relay();
        expect($this->recipients('vote.changed'))->toBe([])
            ->and($this->recipients('post.hidden'))->toHaveCount(2)
            ->and($hide['id'])->not->toBe($vote['id'])
            ->and($hide['data'])->toEqual(['topic_id' => (string) $this->topic->channel_id,
                'message_id' => (string) $this->topic->first_message_id, 'status' => 'hidden', 'revision' => $this->message()->revision]);
        $storedVote = $this->facts('vote.changed')[0];
        expect($storedVote)->toBe($vote);
        $status = $this->rows('outbox_deliveries')->where('source_event_id', $vote['id'])->where('consumer_key', 'acme.audience.channel')->value('status');
        ConformanceProofControl::verify('tests/Integration/Security/ForumEventAudienceTest.php::test_shared_aggregate_delivery_cancels_after_hide_but_tombstone_has_a_distinct_identity', 'forum-event-audience/v1', [
            'withheld_recipients' => $this->recipients('vote.changed'), 'tombstone_recipients' => count($this->recipients('post.hidden')),
            'tombstone_fields' => collect(array_keys($hide['data']))->sort()->values()->all(), 'vote_unchanged' => $storedVote === $vote, 'vote_status' => $status,
            'outcome' => $this->recipients('vote.changed') === [] ? 'rejected' : 'accepted', 'diagnostic' => $status,
        ]);
    }

    public function test_accept_answer_sanitizes_a_withheld_previous_pointer(): void
    {
        $this->prepare('answer.accepted');
        $reply = app(Messages::class)->send(new SendMessage(
            channel: $this->channel()->id, sender: ActorRef::of('user', $this->member->getChatomId()),
            content: MessageDocument::fromPlainText('visible answer'), space: SpaceId::from('forum'),
        ));
        $this->topic->update(['accepted_message_id' => $this->topic->first_message_id]);
        ForumMessage::query()->whereKey($this->topic->first_message_id)->update(['status' => 'hidden']);
        app(ForumOperations::class)->run(ForumPlugin::ACCEPT_ANSWER, $this->owner,
            new AcceptAnswerCommand($this->topic, $this->channel(), $reply->message->id->value, $this->owner));
        expect($this->facts('answer.accepted')[0]['data'])->toEqual([
            'topic_id' => (string) $this->topic->channel_id, 'accepted_message_id' => $reply->message->id->value,
            'previous_accepted_message_id' => null,
        ]);
        expect(fn () => $this->perform('answer.accepted'))->toThrow(MessageNotFoundException::class)
            ->and($this->facts('answer.accepted'))->toHaveCount(1);
        ConformanceProofControl::verify('tests/Integration/Security/ForumEventAudienceTest.php::test_accept_answer_sanitizes_a_withheld_previous_pointer', 'forum-event-audience/v1', [
            'previous_accepted_message_id' => $this->facts('answer.accepted')[0]['data']['previous_accepted_message_id'],
            'fact_count' => count($this->facts('answer.accepted')),
            ...ConformanceProofControl::exceptions(['withheld_answer' => fn () => $this->perform('answer.accepted')]),
        ]);
    }

    public function test_shared_webhook_projection_keeps_exact_identity_and_rechecks_visibility_without_metadata(): void
    {
        $this->prepare('vote.changed');
        $this->perform('vote.changed');
        $row = $this->rows()->where('event', 'chatom.forum.vote.changed')->first();
        $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
        $family = app(EventFamilyRegistry::class)->requireWire($row->event);
        $projector = app(SharedIntegrationPayload::class);
        $wire = $projector->project($family, SpaceId::from('forum'), $payload, ['topic_id', 'score']);
        expect($wire['id'])->toBe($row->event_id)->and($wire['type'])->toBe($row->event)
            ->and($wire['data'])->toEqual(['topic_id' => (string) $this->topic->channel_id, 'score' => 1])
            ->and($wire)->not->toHaveKey('__integration')->not->toHaveKey('chatomactor')
            ->and(json_encode($projector->project($family, SpaceId::from('forum'), $payload, [])))->toContain('"data":{}');
        $this->perform('post.hidden');
        expect(fn () => $projector->project($family, SpaceId::from('forum'), $payload, null))->toThrow(LogicException::class, 'INTEGRATION_EVENT_VISIBILITY_NARROWED');
    }
}
