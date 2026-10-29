<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Tests;

use Acme\ChatomBadge\BadgeServiceProvider;
use Acme\ChatomBadge\Delivery\BadgeNotificationHandler;
use Acme\ChatomBadge\Operations\AwardBadgeCommand;
use Acme\ChatomBadge\Operations\BadgeAwardedFact;
use Acme\ChatomBadge\Tests\Implementers\HeaderSpaceSelector;
use Acme\ChatomBadge\Tests\Support\BadgeActors;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\ArchiveChannel;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Channels\Exceptions\ChannelArchivedException;
use Chatom\ChatomServiceProvider;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Events\Contracts\IntegrationEvents;
use Chatom\Events\EventId;
use Chatom\Events\IntegrationEvent;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\SendMessage;
use Chatom\Operations\Contracts\Operations;
use Chatom\Operations\Data\OperationResult;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Outbox\Data\DeliveryId;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\Enums\DeliveryOutcome;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\PackageTestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use TypeError;

/** Runs in its own installed package, with real operation/receipt/event/delivery wiring. */
class BadgeDurableOperationTest extends PackageTestCase
{
    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, BadgeServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('chatom.actors.providers', [BadgeActors::class]);
        $app['config']->set('chatom.http.space_selector', HeaderSpaceSelector::class);
        $app['config']->set('services.acme_badge', ['url' => 'https://badges.acme.test/notifications', 'revision' => 'badge-notifications-v1']);
    }

    protected function message(): string
    {
        $channel = $this->app->make(Channels::class)->create(new CreateChannel(type: 'messaging', createdBy: ActorRef::of('badge_user', 'owner')));

        return $this->app->make(Messages::class)->send(new SendMessage(
            channel: $channel->id, sender: ActorRef::of('badge_user', 'owner'),
            content: MessageDocument::fromArray(['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'hello']]]]]),
        ))->message->id->value;
    }

    protected function award(string $message, string $key = 'request-1', string $title = 'Gold'): OperationResult
    {
        return $this->app->make(Operations::class)->run('acme.badge.award', SpaceId::from('default'), ActorRef::of('badge_user', 'owner'),
            new AwardBadgeCommand($message, 'badge-1', $title, $key));
    }

    protected function rows(string $table): Builder
    {
        $space = $this->app->make(SpaceDefinitions::class)->default();

        return $this->app['db']->connection($space->connectionName())->table($space->table($table));
    }

    public function test_award_event_delivery_and_projection_commit_once_and_replay_conflicts(): void
    {
        Http::preventStrayRequests();
        $message = $this->message();
        $result = $this->award($message);
        self::assertTrue($result->changed());
        self::assertSame('Gold', $result->fact(BadgeAwardedFact::class)->title);
        self::assertSame(1, $this->rows('badge_awards')->count());
        self::assertSame(1, $this->rows('badge_award_projection')->count());
        self::assertSame(1, $this->rows('outbox')->where('event', 'acme.badge.awarded.integration')->count());
        self::assertSame(1, $this->rows('outbox_deliveries')->where('consumer_key', 'acme.badge.notify')->count());
        self::assertTrue($this->award($message)->replayed());
        self::assertFalse($this->award($message, 'another-key')->changed());
        self::assertSame(1, $this->rows('badge_awards')->count());
        self::assertSame(1, $this->rows('outbox_deliveries')->where('consumer_key', 'acme.badge.notify')->count());
        Http::assertNothingSent();
        $this->expectException(ReceiptConflictException::class);
        $this->award($message, title: 'Silver');
    }

    public function test_outer_rollback_removes_award_event_and_delivery_together(): void
    {
        $message = $this->message();
        $connection = $this->rows('badge_awards')->getConnection();
        $connection->beginTransaction();
        $this->award($message);
        self::assertSame(1, $this->rows('badge_awards')->count());
        $connection->rollBack();
        self::assertSame(0, $this->rows('badge_awards')->count());
        self::assertSame(0, $this->rows('badge_award_projection')->count());
        self::assertSame(0, $this->rows('outbox')->where('event', 'acme.badge.awarded.integration')->count());
        self::assertSame(0, $this->rows('outbox_deliveries')->where('consumer_key', 'acme.badge.notify')->count());
    }

    public function test_archived_channel_rejects_a_new_award_without_creating_any_effects(): void
    {
        Http::preventStrayRequests();
        $message = $this->message();
        self::assertTrue($this->award($message)->changed(), 'An open channel permits the award.');
        $channelId = $this->rows('messages')->where('id', $message)->value('channel_id');
        $channel = $this->rows('channels')->where('id', $channelId)->first();
        $this->app->make(Channels::class)->archive(new ArchiveChannel(
            ChannelId::from($channelId), ActorRef::of('badge_user', 'owner'), (int) $channel->revision,
        ));

        try {
            $this->app->make(Operations::class)->run('acme.badge.award', SpaceId::from('default'), ActorRef::of('badge_user', 'owner'),
                new AwardBadgeCommand($message, 'archived-badge', 'Silver', 'archived-request'));
            self::fail('An archived channel permitted a new award.');
        } catch (ChannelArchivedException $exception) {
            self::assertSame('channel_archived', $exception->errorCode());
        }

        self::assertSame(1, $this->rows('badge_awards')->count());
        self::assertSame(1, $this->rows('badge_award_projection')->count());
        self::assertSame(1, $this->rows('outbox')->where('event', 'acme.badge.awarded.integration')->count());
        self::assertSame(1, $this->rows('outbox_deliveries')->where('consumer_key', 'acme.badge.notify')->count());
        Http::assertNothingSent();
    }

    public function test_scanner_recovers_no_wakeup_and_retry_uses_same_key_after_remote_acceptance(): void
    {
        $message = $this->message();
        $this->award($message);
        $keys = [];
        $effects = [];
        Http::fake(function ($request) use (&$keys, &$effects) {
            self::assertSame(0, $this->rows('badge_awards')->getConnection()->transactionLevel());
            $key = $request->header('Idempotency-Key')[0];
            $keys[] = $key;
            $effects[$key] = true; // Receiver commits before a simulated lost acknowledgement.

            return Http::response([], count($keys) === 1 ? 503 : 200);
        });
        // No queue or AfterCommit notification was sent. The normal scheduling command scans durable rows.
        $this->artisan('chatom:relay', ['--central' => true])->assertSuccessful();
        self::assertCount(1, $keys);
        $this->rows('outbox_deliveries')->where('consumer_key', 'acme.badge.notify')->update(['available_at' => '2000-01-01 00:00:00']);
        $this->artisan('chatom:relay', ['--central' => true])->assertSuccessful();
        self::assertCount(2, $keys);
        self::assertSame($keys[0], $keys[1]);
        self::assertCount(1, $effects, 'A deduplicating receiver applies the effect once; transport attempted twice.');
        self::assertSame('succeeded', $this->rows('outbox_deliveries')->where('consumer_key', 'acme.badge.notify')->value('status'));
    }

    public function test_expired_unacknowledged_lease_replays_after_the_handler_effect(): void
    {
        $message = $this->message();
        $this->award($message);
        $query = $this->rows('outbox_deliveries')->where('consumer_key', 'acme.badge.notify');
        $row = (clone $query)->first();
        $record = new DeliveryRecord(
            DeliveryId::from($row->delivery_id),
            DeliverySource::event($row->source_event_id), $row->source_event_id,
            SpaceId::from('default'), $row->consumer_key, $row->destination_key, 1, 1,
            json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR),
            json_decode($row->scope, true, flags: JSON_THROW_ON_ERROR),
        );
        $keys = [];
        Http::fake(function ($request) use (&$keys) {
            self::assertSame(0, $this->rows('badge_awards')->getConnection()->transactionLevel());
            $keys[] = $request->header('Idempotency-Key')[0];

            return Http::response([], 200);
        });
        // Model the durable crash boundary: lease committed, transport effect succeeded, no settlement written.
        (clone $query)->update(['status' => 'leased', 'lease_token' => '00000000-0000-4000-8000-000000000001', 'attempts' => 1, 'leased_until' => '2000-01-01 00:00:00']);
        $result = $this->app->make(BadgeNotificationHandler::class)->deliver($record);
        self::assertSame(DeliveryOutcome::Succeeded, $result->outcome);
        self::assertSame('leased', (clone $query)->value('status'));
        // A fresh normal scanner recovers the expired lease; there was no successful acknowledgement.
        $this->artisan('chatom:relay', ['--central' => true])->assertSuccessful();
        self::assertSame([$record->idempotencyKey, $record->idempotencyKey], $keys);
        self::assertSame('succeeded', (clone $query)->value('status'));
    }

    public function test_route_uses_server_actor_and_space_and_requires_an_idempotency_key(): void
    {
        $message = $this->message();
        $uri = '/api/v1/chatom/badges/'.$message;
        $this->postJson($uri, ['title' => 'Gold', 'instance_id' => 'badge-1'])->assertUnauthorized();
        $this->withHeader('X-Badge-Actor', 'owner')->postJson($uri, ['title' => 'Gold', 'instance_id' => 'badge-1'])->assertUnprocessable();
        $this->withHeaders(['X-Badge-Actor' => 'owner', 'Idempotency-Key' => 'http-1'])->postJson($uri, [
            'title' => 'Gold', 'instance_id' => 'badge-1', 'actor' => 'attacker', 'space' => 'attacker',
        ])->assertCreated();
        self::assertSame(1, $this->rows('badge_awards')->count());
    }

    public function test_fact_rejects_a_mutable_model_in_scalar_payload(): void
    {
        $this->expectException(TypeError::class);
        new BadgeAwardedFact('id', 'message', 'instance', new class extends Model {}, 'default', 'now');
    }

    public function test_shared_event_rejects_viewer_fields_and_rolls_back_the_award(): void
    {
        $message = $this->message();
        $recorder = $this->app->make(IntegrationEvents::class);
        $this->app->instance(IntegrationEvents::class, new class($recorder) implements IntegrationEvents
        {
            public function __construct(private IntegrationEvents $recorder) {}

            public function record(OperationContext $context, IntegrationEvent $event): EventId
            {
                return $this->recorder->record($context, new IntegrationEvent(
                    $event->familyKey, $event->occurrenceKey, $event->subject,
                    [...$event->data, 'viewer' => ['unread_count' => 3]], $event->resourceRevision,
                ));
            }
        });

        try {
            $this->award($message);
            self::fail('A private field escaped the shared event schema.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('INTEGRATION_EVENT_PAYLOAD_INVALID', $exception->getMessage());
        }
        self::assertSame(0, $this->rows('badge_awards')->count());
        self::assertSame(0, $this->rows('badge_award_projection')->count());
        self::assertSame(0, $this->rows('outbox_deliveries')->where('consumer_key', 'acme.badge.notify')->count());
    }

    public function test_failure_after_record_rolls_back_event_and_persisted_award(): void
    {
        $message = $this->message();
        $recorder = $this->app->make(IntegrationEvents::class);
        $this->app->instance(IntegrationEvents::class, new class($recorder) implements IntegrationEvents
        {
            public function __construct(private IntegrationEvents $recorder) {}

            public function record(OperationContext $context, IntegrationEvent $event): EventId
            {
                $this->recorder->record($context, $event);

                throw new RuntimeException('simulated Record failure');
            }
        });

        try {
            $this->award($message);
            self::fail('The injected failure did not execute.');
        } catch (RuntimeException $exception) {
            self::assertSame('simulated Record failure', $exception->getMessage());
        }
        self::assertSame(0, $this->rows('badge_awards')->count());
        self::assertSame(0, $this->rows('outbox')->where('event', 'acme.badge.awarded.integration')->count());
        self::assertSame(0, $this->rows('outbox_deliveries')->where('consumer_key', 'acme.badge.notify')->count());
    }
}
