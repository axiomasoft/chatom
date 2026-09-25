<?php

declare(strict_types=1);

use Chatom\Contracts\Chatable;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Enums\Members\MemberRole;
use Chatom\Enums\Messages\MessageStatus;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Concerns\HasChatomPanel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;
use Chatom\Models\Webhooks\OutboxMessage;
use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Chatom\Schema\PanelTablesBuilder;
use Chatom\Services\Messages\MessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Proves MessageService::send honours a panel: a SendMessageData carrying
 * panel:'crm' drives the whole pipeline through the panel's per-panel (prefixed)
 * schema — the channel/membership lookups, the AuthorizeSender grant evaluation
 * and PersistMessage all land in crm_chat_* via the panel model map (D3/D13),
 * while the row never appears in the shared default chatom_messages.
 *
 * RefreshDatabase still builds the default chatom_* schema; the prefixed panel
 * tables, including its durable outbox, are created on top.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('chatom.drivers.broadcast', 'null');

    $this->panel = (new Panel)
        ->id('crm')
        ->tablePrefix('crm_chat')
        ->channelType('messaging')
        ->models([
            'channel' => CrmPanelChannel::class,
            'member' => CrmPanelMember::class,
            'message' => CrmPanelMessage::class,
        ]);

    $registry = new PanelRegistry;
    $registry->register((new Panel)->id('default')->channelType('messaging'));
    $registry->register($this->panel);
    app()->instance(PanelRegistry::class, $registry);

    (new PanelTablesBuilder)->createAll($this->panel);
});

afterEach(function (): void {
    (new PanelTablesBuilder)->dropAll($this->panel);
});

function crmSender(): Chatable
{
    return new class implements Chatable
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

it('sends a message into the panel-prefixed messages table, not the default one', function (): void {
    $sender = crmSender();

    $channel = CrmPanelChannel::query()->create([
        'type' => 'messaging',
        'created_by' => (string) $sender->getChatomId(),
    ]);

    CrmPanelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'user_id' => $sender->getChatomId(),
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    $message = app(MessageService::class)->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'panel routed',
        panel: 'crm',
    ));

    expect($message)->toBeInstanceOf(CrmPanelMessage::class)
        ->and($message->getTable())->toBe('crm_chat_messages')
        ->and($message->status)->toBe(MessageStatus::Sent)
        ->and($message->body)->toBe('panel routed');

    // The row physically lives in the prefixed table...
    expect(Schema::hasTable('crm_chat_messages'))->toBeTrue()
        ->and(CrmPanelMessage::query()->whereKey($message->getKey())->exists())->toBeTrue()
        // ...and NOT in the shared default-panel messages table.
        ->and(Message::query()->where('channel_id', $channel->getKey())->exists())->toBeFalse();

    // The webhook intent shares the panel storage boundary with the message.
    $outbox = DB::table($this->panel->table('outbox'))->where('event', 'message.created')->first();

    expect($outbox)->not->toBeNull()
        ->and($outbox->panel)->toBe('crm')
        ->and($outbox->event_id)->toBe("message.created:{$message->getKey()}")
        ->and(OutboxMessage::query()->where('event_id', $outbox->event_id)->exists())->toBeFalse();
});

/**
 * Thin per-panel models bound into the crm panel's model map — exactly what
 * chatom:make-panel scaffolds: a base-model subclass with HasChatomPanel plus the
 * panel and entity it belongs to, so getTable() resolves to crm_chat_*.
 */
class CrmPanelChannel extends Channel
{
    use HasChatomPanel;

    protected string $chatomPanel = 'crm';

    protected string $chatomEntity = 'channels';
}

class CrmPanelMember extends ChannelMember
{
    use HasChatomPanel;

    protected string $chatomPanel = 'crm';

    protected string $chatomEntity = 'members';
}

class CrmPanelMessage extends Message
{
    use HasChatomPanel;

    protected string $chatomPanel = 'crm';

    protected string $chatomEntity = 'messages';
}
