<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Outbox\Internal\Models\OutboxMessage;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;
use Chatom\Spaces\Space;
use Chatom\Testkit\SchemaFixtures;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Proves MessageService::send honours a space: a SendMessageInput carrying
 * space:'crm' drives the whole pipeline through the space's per-space (prefixed)
 * schema — the channel/membership lookups, the AuthorizeSender grant evaluation
 * and PersistMessage all land in crm_chat_* via the space model map,
 * while the row never appears in the shared default chatom_messages.
 *
 * As in SpaceAwareModelTest, this case creates and reverses both schemas without an outer test
 * transaction: MySQL DDL implicitly commits, while send owns its transaction.
 */
beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');

    $this->space = (new Space)
        ->id('crm')
        ->tablePrefix('crm_chat')
        ->channelType('messaging')
        ->models([
            'channel' => CrmSpaceChannel::class,
            'member' => CrmSpaceMember::class,
            'message' => CrmSpaceMessage::class,
        ]);

    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, (new Space)->id('default')->channelType('messaging'));
    $registry = spaceRegistryFixture($registry, $this->space);
    $this->space = $registry->get($this->space->getId());
    app()->instance(SpaceRegistry::class, $registry);

    (new SchemaFixtures)->migrate($registry->get('default'));
    (new SchemaFixtures)->migrate($this->space);
});

afterEach(function (): void {
    (new SchemaFixtures)->rollback($this->space);
    (new SchemaFixtures)->rollback(app(SpaceRegistry::class)->get('default'));
});

function crmSender(): Actor
{
    return new class implements Actor
    {
        public function getChatomId(): string|int
        {
            return 'eb7dd81b-c817-047f-0a97-6e6b3b1db5ff';
        }

        public function getChatomName(): string
        {
            return 'CRM User';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

it('sends a message into the space-prefixed messages table, not the default one', function (): void {
    $sender = crmSender();

    $channel = CrmSpaceChannel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => (string) $sender->getChatomId(),
    ]);

    CrmSpaceMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $sender->getChatomId(),
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    $message = app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'space routed',
        space: 'crm',
    ));

    expect($message)->toBeInstanceOf(CrmSpaceMessage::class)
        ->and($message->getTable())->toBe('crm_chat_messages')
        ->and($message->status)->toBe(MessageStatus::Sent)
        ->and($message->body)->toBe('space routed');

    // The row physically lives in the prefixed table...
    expect(Schema::hasTable('crm_chat_messages'))->toBeTrue()
        ->and(CrmSpaceMessage::query()->whereKey($message->getKey())->exists())->toBeTrue()
        // ...and NOT in the shared default-space messages table.
        ->and(Message::query()->where('channel_id', $channel->getKey())->exists())->toBeFalse();

    // The webhook intent shares the space storage boundary with the message.
    $outbox = DB::table($this->space->table('outbox'))->where('event', 'message.created')->first();

    expect($outbox)->not->toBeNull()
        ->and($outbox->space)->toBe('crm')
        ->and($outbox->event_id)->toBe("message.created:{$message->getKey()}")
        ->and(OutboxMessage::query()->where('event_id', $outbox->event_id)->exists())->toBeFalse();
});

/**
 * Thin per-space models bound into the crm space's model map — exactly what
 * chatom:make-space scaffolds: a base-model subclass with HasChatomSpace plus the
 * space and entity it belongs to, so getTable() resolves to crm_chat_*.
 */
