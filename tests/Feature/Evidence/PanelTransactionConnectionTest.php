<?php

declare(strict_types=1);

use Chatom\Attachments\Models\Attachment;
use Chatom\Contracts\Chatable;
use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Enums\Members\MemberRole;
use Chatom\Enums\Messages\MessageStatus;
use Chatom\Enums\Messages\MessageType;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Concerns\HasChatomPanel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;
use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Chatom\Schema\PanelTablesBuilder;
use Chatom\Services\Messages\MessageService;
use Chatom\Support\PanelTransaction;
use Chatom\Tests\Support\Database\IsolatedPanelDatabase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

/**
 * Connection identity is diagnostic; domain-visible rows are acceptance (P03.3).
 * SQLite file connections are the supported SQLite profile. PostgreSQL uses a
 * guarded schema on the test database. Read replicas are not consulted.
 */
afterEach(function (): void {
    IsolatedPanelDatabase::tearDown();
});

function txnSender(): Chatable
{
    return new class implements Chatable
    {
        public function getChatomId(): string|int
        {
            return 'cccccccc-cccc-7ccc-cccc-cccccccccccc';
        }

        public function getChatomName(): string
        {
            return 'Txn User';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function txnBind(Panel $panel): void
{
    $registry = new PanelRegistry;
    $registry->register((new Panel)->id('default')->channelType('messaging'));
    $registry->register($panel);
    app()->instance(PanelRegistry::class, $registry);
}

function txnSeat(Chatable $sender): Channel
{
    $channel = TxnAlphaChannel::query()->create([
        'type' => 'messaging',
        'created_by' => (string) $sender->getChatomId(),
    ]);

    TxnAlphaMember::query()->create([
        'channel_id' => $channel->getKey(),
        'user_id' => $sender->getChatomId(),
        'channel_role' => MemberRole::Owner,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

it('opens the send transaction on the panel connection and shares it with atomic queries', function (): void {
    IsolatedPanelDatabase::register('panel_alpha');

    $panel = (new Panel)
        ->id('alpha')
        ->connection('panel_alpha')
        ->channelType('messaging')
        ->models([
            'channel' => TxnAlphaChannel::class,
            'member' => TxnAlphaMember::class,
            'message' => TxnAlphaMessage::class,
            'attachment' => TxnAlphaAttachment::class,
        ]);
    txnBind($panel);
    (new PanelTablesBuilder)->createAll($panel);

    $sender = txnSender();
    $channel = txnSeat($sender);
    $seen = (object) ['connection' => null, 'inTransaction' => false];

    DB::connection('panel_alpha')->listen(function () use ($seen): void {
        $seen->connection = 'panel_alpha';

        if (DB::connection('panel_alpha')->transactionLevel() > 0) {
            $seen->inTransaction = true;
        }
    });

    $message = app(MessageService::class)->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'named connection',
        panel: 'alpha',
    ));

    expect($message->getConnectionName())->toBe('panel_alpha')
        ->and($seen->connection)->toBe('panel_alpha')
        ->and($seen->inTransaction)->toBeTrue()
        ->and(TxnAlphaMessage::query()->whereKey($message->getKey())->exists())->toBeTrue()
        ->and(Schema::connection('panel_alpha')->hasTable('chatom_messages'))->toBeTrue();
});

it('rolls back declared panel writes when a post-persist pipe fails', function (): void {
    IsolatedPanelDatabase::register('panel_alpha');

    $panel = (new Panel)
        ->id('alpha')
        ->connection('panel_alpha')
        ->channelType('messaging')
        ->pipes([TxnBoomPipe::class])
        ->models([
            'channel' => TxnAlphaChannel::class,
            'member' => TxnAlphaMember::class,
            'message' => TxnAlphaMessage::class,
            'attachment' => TxnAlphaAttachment::class,
        ]);
    txnBind($panel);
    (new PanelTablesBuilder)->createAll($panel);

    $sender = txnSender();
    $channel = txnSeat($sender);

    expect(fn () => app(MessageService::class)->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'must roll back',
        panel: 'alpha',
    )))->toThrow(RuntimeException::class, 'boom after persist on named connection');

    expect(DB::connection('panel_alpha')->table('chatom_messages')->count())->toBe(0);
});

it('binds after-commit callbacks to the panel connection, not the default', function (): void {
    IsolatedPanelDatabase::register('panel_alpha');

    $panel = (new Panel)
        ->id('alpha')
        ->connection('panel_alpha')
        ->channelType('messaging');
    txnBind($panel);

    $fired = false;
    DB::connection('panel_alpha')->beginTransaction();

    PanelTransaction::afterCommit($panel, function () use (&$fired): void {
        $fired = true;
    });

    DB::connection('testing')->beginTransaction();
    DB::connection('testing')->commit();
    expect($fired)->toBeFalse();

    DB::connection('panel_alpha')->commit();
    expect($fired)->toBeTrue();
});

it('cannot let a default-connection failure commit or roll back a custom-panel transaction', function (): void {
    IsolatedPanelDatabase::register('panel_alpha');

    $panel = (new Panel)
        ->id('alpha')
        ->connection('panel_alpha')
        ->channelType('messaging')
        ->models([
            'channel' => TxnAlphaChannel::class,
            'member' => TxnAlphaMember::class,
            'message' => TxnAlphaMessage::class,
            'attachment' => TxnAlphaAttachment::class,
        ]);
    txnBind($panel);
    (new PanelTablesBuilder)->createAll($panel);

    $sender = txnSender();
    $channel = txnSeat($sender);

    DB::connection('panel_alpha')->beginTransaction();
    TxnAlphaMessage::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_id' => (string) $sender->getChatomId(),
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => 'independent of default',
    ]);

    $testingLevel = DB::connection('testing')->transactionLevel();

    try {
        DB::connection('testing')->transaction(function (): void {
            throw new RuntimeException('default boom');
        });
    } catch (RuntimeException) {
    }

    DB::connection('panel_alpha')->commit();

    expect(DB::connection('panel_alpha')->table('chatom_messages')->count())->toBe(1)
        ->and(DB::connection('testing')->transactionLevel())->toBe($testingLevel);
});

class TxnAlphaChannel extends Channel
{
    use HasChatomPanel;

    protected string $chatomPanel = 'alpha';

    protected string $chatomEntity = 'channels';
}

class TxnAlphaMember extends ChannelMember
{
    use HasChatomPanel;

    protected string $chatomPanel = 'alpha';

    protected string $chatomEntity = 'members';
}

class TxnAlphaMessage extends Message
{
    use HasChatomPanel;

    protected string $chatomPanel = 'alpha';

    protected string $chatomEntity = 'messages';
}

class TxnAlphaAttachment extends Attachment
{
    use HasChatomPanel;

    protected string $chatomPanel = 'alpha';

    protected string $chatomEntity = 'attachments';
}

class TxnBoomPipe implements MessagePipe
{
    public function handle(mixed $passable, Closure $next): mixed
    {
        throw new RuntimeException('boom after persist on named connection');
    }
}
