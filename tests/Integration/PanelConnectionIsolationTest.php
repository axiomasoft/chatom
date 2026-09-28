<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Chatable;
use Chatom\Attachments\Models\Attachment;
use Chatom\Channels\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Forum\ForumPanelProvider;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Internal\Schema\ForumModerationTables;
use Chatom\Forum\Moderation\Internal\Models\ForumFlag;
use Chatom\Forum\Moderation\Internal\Models\ForumModerationAction;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Data\SendMessageData;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Schema\PanelTablesBuilder;
use Chatom\Spaces\Exceptions\MixedConnectionException;
use Chatom\Spaces\Exceptions\UnknownPanelConnectionException;
use Chatom\Spaces\Models\Concerns\HasChatomPanel;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelRegistry;
use Chatom\Spaces\PanelTransaction;
use Chatom\Testkit\Internal\Services\IsolatedPanelDatabase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

afterEach(function (): void {
    IsolatedPanelDatabase::tearDown();
});

it('keeps forum moderation and flag rows in the forum panel transaction', function (): void {
    IsolatedPanelDatabase::register('panel_forum');
    $panel = (new ForumPanelProvider)->resolve()->connection('panel_forum');
    app(PanelRegistry::class)->register($panel);

    (new PanelTablesBuilder)->createAll($panel);
    (new ForumModerationTables)->createModerationTables($panel);

    expect((new ForumFlag)->getConnectionName())->toBe('panel_forum')
        ->and((new ForumModerationAction)->getConnectionName())->toBe('panel_forum')
        ->and(Schema::connection('panel_forum')->hasTable(ForumFlag::TABLE))->toBeTrue()
        ->and(Schema::connection('panel_forum')->hasTable(ForumModerationAction::TABLE))->toBeTrue();

    ForumChannel::query()->create([
        'id' => 'cccccccc-cccc-7ccc-cccc-cccccccccccc',
        'type' => 'forum_topic',
        'created_by' => 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa',
    ]);
    ForumMessage::query()->create([
        'id' => 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb',
        'channel_id' => 'cccccccc-cccc-7ccc-cccc-cccccccccccc',
        'sender_id' => 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa',
        'type' => 'regular',
        'status' => 'sent',
        'body' => 'moderation fixture',
    ]);

    try {
        PanelTransaction::run($panel, function (): void {
            ForumFlag::query()->create([
                'message_id' => 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb',
                'flagger_member_id' => 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa',
                'reason' => 'review',
            ]);
            ForumModerationAction::query()->create([
                'message_id' => 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb',
                'action' => ForumModerationAction::ACTION_HIDE,
                'actor_id' => 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa',
            ]);

            throw new RuntimeException('roll back forum panel');
        });
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('roll back forum panel');
    }

    expect(ForumFlag::query()->count())->toBe(0)
        ->and(ForumModerationAction::query()->count())->toBe(0)
        ->and(DB::connection('panel_forum')->table(ForumFlag::TABLE)->count())->toBe(0)
        ->and(DB::connection('panel_forum')->table(ForumModerationAction::TABLE)->count())->toBe(0);
});

function isolationSender(): Chatable
{
    return new class implements Chatable
    {
        public function getChatomId(): string|int
        {
            return 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa';
        }

        public function getChatomName(): string
        {
            return 'Isolation User';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function isolationBindPanels(Panel $alpha, Panel $beta): PanelRegistry
{
    $registry = new PanelRegistry;
    $registry->register((new Panel)->id('default')->channelType('messaging'));
    $registry->register($alpha);
    $registry->register($beta);
    app()->instance(PanelRegistry::class, $registry);

    return $registry;
}

function isolationSeat(string $panel, Chatable $sender): Channel
{
    $channelClass = $panel === 'alpha' ? IsolationAlphaChannel::class : IsolationBetaChannel::class;
    $memberClass = $panel === 'alpha' ? IsolationAlphaMember::class : IsolationBetaMember::class;
    $sharedId = 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb';

    $channel = $channelClass::query()->create([
        'id' => $sharedId,
        'type' => 'messaging',
        'created_by' => (string) $sender->getChatomId(),
    ]);

    $memberClass::query()->create([
        'channel_id' => $channel->getKey(),
        'user_id' => $sender->getChatomId(),
        'channel_role' => MemberRole::Owner,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

it('keeps overlapping ids on two named connections physically isolated', function (): void {
    IsolatedPanelDatabase::register('panel_alpha');
    IsolatedPanelDatabase::register('panel_beta');

    $alpha = (new Panel)
        ->id('alpha')
        ->connection('panel_alpha')
        ->channelType('messaging')
        ->models([
            'channel' => IsolationAlphaChannel::class,
            'member' => IsolationAlphaMember::class,
            'message' => IsolationAlphaMessage::class,
            'attachment' => IsolationAlphaAttachment::class,
        ]);
    $beta = (new Panel)
        ->id('beta')
        ->connection('panel_beta')
        ->channelType('messaging')
        ->models([
            'channel' => IsolationBetaChannel::class,
            'member' => IsolationBetaMember::class,
            'message' => IsolationBetaMessage::class,
            'attachment' => IsolationBetaAttachment::class,
        ]);

    isolationBindPanels($alpha, $beta);
    (new PanelTablesBuilder)->createAll($alpha);
    (new PanelTablesBuilder)->createAll($beta);

    expect(Schema::connection('panel_alpha')->hasTable('chatom_messages'))->toBeTrue()
        ->and(Schema::connection('panel_beta')->hasTable('chatom_messages'))->toBeTrue()
        ->and(Schema::connection('panel_alpha')->hasTable('chatom_channels'))->toBeTrue();

    $sender = isolationSender();
    isolationSeat('alpha', $sender);
    isolationSeat('beta', $sender);

    $alphaMessage = app(MessageService::class)->send(new SendMessageData(
        channelId: 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb',
        sender: $sender,
        body: 'alpha only',
        panel: 'alpha',
        clientMessageId: 'shared-panel-key',
    ));
    $betaMessage = app(MessageService::class)->send(new SendMessageData(
        channelId: 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb',
        sender: $sender,
        body: 'beta only',
        panel: 'beta',
        clientMessageId: 'shared-panel-key',
    ));

    expect($alphaMessage->getConnectionName())->toBe('panel_alpha')
        ->and($betaMessage->getConnectionName())->toBe('panel_beta')
        ->and(IsolationAlphaMessage::query()->whereKey($alphaMessage->getKey())->exists())->toBeTrue()
        ->and(IsolationBetaMessage::query()->whereKey($alphaMessage->getKey())->exists())->toBeFalse()
        ->and(IsolationBetaMessage::query()->whereKey($betaMessage->getKey())->exists())->toBeTrue()
        ->and(IsolationAlphaMessage::query()->whereKey($betaMessage->getKey())->exists())->toBeFalse()
        ->and(DB::connection('panel_alpha')->table('chatom_messages')->count())->toBe(1)
        ->and(DB::connection('panel_beta')->table('chatom_messages')->count())->toBe(1)
        ->and(DB::connection('panel_alpha')->table('chatom_receipts')->count())->toBe(1)
        ->and(DB::connection('panel_beta')->table('chatom_receipts')->count())->toBe(1);
});

it('does not create tables on another named connection', function (): void {
    IsolatedPanelDatabase::register('panel_alpha');
    IsolatedPanelDatabase::register('panel_beta');

    $alpha = (new Panel)->id('alpha')->connection('panel_alpha')->channelType('messaging');
    $beta = (new Panel)->id('beta')->connection('panel_beta')->channelType('messaging');
    isolationBindPanels($alpha, $beta);

    (new PanelTablesBuilder)->createAll($alpha);

    expect(Schema::connection('panel_alpha')->hasTable('chatom_messages'))->toBeTrue()
        ->and(Schema::connection('panel_beta')->hasTable('chatom_messages'))->toBeFalse();
});

it('fails closed when the named connection is not declared', function (): void {
    $panel = (new Panel)->id('ghost')->connection('missing_tenant')->channelType('messaging');
    $registry = new PanelRegistry;
    $registry->register((new Panel)->id('default')->channelType('messaging'));
    $registry->register($panel);
    app()->instance(PanelRegistry::class, $registry);

    expect(fn () => (new PanelTablesBuilder)->createAll($panel))
        ->toThrow(UnknownPanelConnectionException::class, 'Unknown panel database connection [missing_tenant].');
});

it('lets an explicit alias share the named connection and conversation rows', function (): void {
    IsolatedPanelDatabase::register('panel_alpha');

    $alpha = (new Panel)
        ->id('alpha')
        ->connection('panel_alpha')
        ->channelType('messaging')
        ->models([
            'channel' => IsolationAlphaChannel::class,
            'member' => IsolationAlphaMember::class,
            'message' => IsolationAlphaMessage::class,
            'attachment' => IsolationAlphaAttachment::class,
        ]);
    $alias = (new Panel)
        ->id('crm-alias')
        ->aliasOf('alpha')
        ->connection('panel_alpha')
        ->channelType('messaging')
        ->models([
            'channel' => IsolationAlphaChannel::class,
            'member' => IsolationAlphaMember::class,
            'message' => IsolationAlphaMessage::class,
            'attachment' => IsolationAlphaAttachment::class,
        ]);

    $registry = new PanelRegistry;
    $registry->register((new Panel)->id('default')->channelType('messaging'));
    $registry->register($alpha);
    $registry->register($alias);
    app()->instance(PanelRegistry::class, $registry);
    (new PanelTablesBuilder)->createAll($alpha);

    $sender = isolationSender();
    isolationSeat('alpha', $sender);

    $message = app(MessageService::class)->send(new SendMessageData(
        channelId: 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb',
        sender: $sender,
        body: 'alias shared row',
        panel: 'crm-alias',
    ));

    expect($message->getConnectionName())->toBe('panel_alpha')
        ->and(IsolationAlphaMessage::query()->whereKey($message->getKey())->exists())->toBeTrue()
        ->and(DB::connection('panel_alpha')->table('chatom_messages')->count())->toBe(1);
});

it('rejects a model that would write on a different connection than the panel', function (): void {
    IsolatedPanelDatabase::register('panel_alpha');

    $panel = (new Panel)
        ->id('alpha')
        ->connection('panel_alpha')
        ->channelType('messaging')
        ->models([
            'channel' => Channel::class,
            'member' => ChannelMember::class,
            'message' => Message::class,
        ]);

    $registry = new PanelRegistry;
    $registry->register((new Panel)->id('default')->channelType('messaging'));
    $registry->register($panel);
    app()->instance(PanelRegistry::class, $registry);
    (new PanelTablesBuilder)->createAll($panel);

    expect(fn () => app(ChannelRepository::class)->create(
        attributes: [
            'type' => 'messaging',
            'created_by' => 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa',
        ],
        panel: 'alpha',
    ))->toThrow(MixedConnectionException::class);
});

class IsolationAlphaChannel extends Channel
{
    use HasChatomPanel;

    protected string $chatomPanel = 'alpha';

    protected string $chatomEntity = 'channels';
}

class IsolationAlphaMember extends ChannelMember
{
    use HasChatomPanel;

    protected string $chatomPanel = 'alpha';

    protected string $chatomEntity = 'members';
}

class IsolationAlphaMessage extends Message
{
    use HasChatomPanel;

    protected string $chatomPanel = 'alpha';

    protected string $chatomEntity = 'messages';
}

class IsolationAlphaAttachment extends Attachment
{
    use HasChatomPanel;

    protected string $chatomPanel = 'alpha';

    protected string $chatomEntity = 'attachments';
}

class IsolationBetaChannel extends Channel
{
    use HasChatomPanel;

    protected string $chatomPanel = 'beta';

    protected string $chatomEntity = 'channels';
}

class IsolationBetaMember extends ChannelMember
{
    use HasChatomPanel;

    protected string $chatomPanel = 'beta';

    protected string $chatomEntity = 'members';
}

class IsolationBetaMessage extends Message
{
    use HasChatomPanel;

    protected string $chatomPanel = 'beta';

    protected string $chatomEntity = 'messages';
}

class IsolationBetaAttachment extends Attachment
{
    use HasChatomPanel;

    protected string $chatomPanel = 'beta';

    protected string $chatomEntity = 'attachments';
}
