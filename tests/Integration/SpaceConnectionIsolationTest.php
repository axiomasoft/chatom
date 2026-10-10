<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Attachments\Models\Attachment;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Internal\Models\DefaultChannel;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Internal\Services\CompiledSections;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Forum\ForumSpaceProvider;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Moderation\Internal\Models\ForumFlag;
use Chatom\Forum\Moderation\Internal\Models\ForumModerationAction;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Internal\Models\DefaultChannelMember;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Models\DefaultMessage;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Exceptions\MixedConnectionException;
use Chatom\Spaces\Exceptions\UnknownSpaceConnectionException;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\SchemaFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->bootedSpaces = app(SpaceRegistry::class);
    $this->bootedSchema = app(CompiledSchema::class);
});

afterEach(function (): void {
    // Teardown rolls the default migrations back through the booted schema: it must not name a forgotten connection.
    app()->instance(SpaceRegistry::class, $this->bootedSpaces);
    app()->instance(CompiledSchema::class, $this->bootedSchema);
    app()->forgetInstance(SchemaStepRunner::class);
    IsolatedSpaceDatabase::tearDown();
});

it('keeps forum moderation and flag rows in the forum space transaction', function (): void {
    IsolatedSpaceDatabase::register('space_forum');
    $space = (new ForumSpaceProvider)->resolve(new CompiledSections(app(RuntimeDefinitions::class)->settings, [], []))->connection('space_forum');
    $registry = spaceRegistryFixture(app(SpaceRegistry::class), $space);
    $space = $registry->get($space->getId());

    (new SchemaFixtures)->migrate($space);

    expect((new ForumFlag)->getConnectionName())->toBe('space_forum')
        ->and((new ForumModerationAction)->getConnectionName())->toBe('space_forum')
        ->and(Schema::connection('space_forum')->hasTable((new ForumFlag)->getTable()))->toBeTrue()
        ->and(Schema::connection('space_forum')->hasTable((new ForumModerationAction)->getTable()))->toBeTrue();

    ForumChannel::query()->create([
        'id' => 'cccccccc-cccc-7ccc-cccc-cccccccccccc',
        'type' => 'forum_topic',
        'created_by_type' => 'user', 'created_by_id' => 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa',
    ]);
    ForumMessage::query()->create([
        'id' => 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb',
        'channel_id' => 'cccccccc-cccc-7ccc-cccc-cccccccccccc',
        'sender_type' => 'user', 'sender_id' => 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa',
        'type' => 'regular',
        'status' => 'sent',
        'body' => 'moderation fixture',
    ]);

    try {
        app(SpaceTransactions::class)->run($space->spaceId(), function (): void {
            ForumFlag::query()->create([
                'message_id' => 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb',
                'flagger_member_type' => 'user',
                'flagger_member_id' => 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa',
                'reason' => 'review',
            ]);
            ForumModerationAction::query()->create([
                'message_id' => 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb',
                'action' => ForumModerationAction::ACTION_HIDE,
                'actor_type' => 'user',
                'actor_id' => 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa',
            ]);

            throw new RuntimeException('roll back forum space');
        });
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('roll back forum space');
    }

    expect(ForumFlag::query()->count())->toBe(0)
        ->and(ForumModerationAction::query()->count())->toBe(0)
        ->and(DB::connection('space_forum')->table((new ForumFlag)->getTable())->count())->toBe(0)
        ->and(DB::connection('space_forum')->table((new ForumModerationAction)->getTable())->count())->toBe(0);
});

function isolationSender(): Actor
{
    return new class implements Actor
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

function isolationBindSpaces(Space $alpha, Space $beta): SpaceRegistry
{
    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, (new Space)->id('default')->channelType('messaging'));
    $registry = spaceRegistryFixture($registry, $alpha);
    $registry = spaceRegistryFixture($registry, $beta);
    app()->instance(SpaceRegistry::class, $registry);

    return $registry;
}

function isolationSeat(string $space, Actor $sender): Channel
{
    $channelClass = $space === 'alpha' ? IsolationAlphaChannel::class : IsolationBetaChannel::class;
    $memberClass = $space === 'alpha' ? IsolationAlphaMember::class : IsolationBetaMember::class;
    $sharedId = 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb';

    $channel = $channelClass::query()->create([
        'id' => $sharedId,
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => (string) $sender->getChatomId(),
    ]);

    $memberClass::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $sender->getChatomId(),
        'channel_role' => MemberRole::Owner,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

it('keeps overlapping ids on two named connections physically isolated', function (): void {
    IsolatedSpaceDatabase::register('space_alpha');
    IsolatedSpaceDatabase::register('space_beta');

    $alpha = (new Space)
        ->id('alpha')->tablePrefix('chatom')
        ->connection('space_alpha')
        ->channelType('messaging')
        ->models([
            'channel' => IsolationAlphaChannel::class,
            'member' => IsolationAlphaMember::class,
            'message' => IsolationAlphaMessage::class,
            'attachment' => IsolationAlphaAttachment::class,
        ]);
    $beta = (new Space)
        ->id('beta')->tablePrefix('chatom')
        ->connection('space_beta')
        ->channelType('messaging')
        ->models([
            'channel' => IsolationBetaChannel::class,
            'member' => IsolationBetaMember::class,
            'message' => IsolationBetaMessage::class,
            'attachment' => IsolationBetaAttachment::class,
        ]);

    $registry = isolationBindSpaces($alpha, $beta);
    $alpha = $registry->get('alpha');
    $beta = $registry->get('beta');
    (new SchemaFixtures)->migrate($alpha);
    (new SchemaFixtures)->migrate($beta);

    expect(Schema::connection('space_alpha')->hasTable('chatom_messages'))->toBeTrue()
        ->and(Schema::connection('space_beta')->hasTable('chatom_messages'))->toBeTrue()
        ->and(Schema::connection('space_alpha')->hasTable('chatom_channels'))->toBeTrue();

    $sender = isolationSender();
    isolationSeat('alpha', $sender);
    isolationSeat('beta', $sender);

    $alphaMessage = app(MessageService::class)->send(new SendMessageInput(
        channelId: 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb',
        sender: $sender,
        body: 'alpha only',
        space: 'alpha',
        clientMessageId: 'shared-space-key',
    ));
    $betaMessage = app(MessageService::class)->send(new SendMessageInput(
        channelId: 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb',
        sender: $sender,
        body: 'beta only',
        space: 'beta',
        clientMessageId: 'shared-space-key',
    ));

    expect($alphaMessage->getConnectionName())->toBe('space_alpha')
        ->and($betaMessage->getConnectionName())->toBe('space_beta')
        ->and(IsolationAlphaMessage::query()->whereKey($alphaMessage->getKey())->exists())->toBeTrue()
        ->and(IsolationBetaMessage::query()->whereKey($alphaMessage->getKey())->exists())->toBeFalse()
        ->and(IsolationBetaMessage::query()->whereKey($betaMessage->getKey())->exists())->toBeTrue()
        ->and(IsolationAlphaMessage::query()->whereKey($betaMessage->getKey())->exists())->toBeFalse()
        ->and(DB::connection('space_alpha')->table('chatom_messages')->count())->toBe(1)
        ->and(DB::connection('space_beta')->table('chatom_messages')->count())->toBe(1)
        ->and(DB::connection('space_alpha')->table('chatom_receipts')->count())->toBe(1)
        ->and(DB::connection('space_beta')->table('chatom_receipts')->count())->toBe(1);
});

it('does not create tables on another named connection', function (): void {
    IsolatedSpaceDatabase::register('space_alpha');
    IsolatedSpaceDatabase::register('space_beta');

    $alpha = (new Space)->id('alpha')->tablePrefix('chatom')->connection('space_alpha')->channelType('messaging');
    $beta = (new Space)->id('beta')->tablePrefix('chatom')->connection('space_beta')->channelType('messaging');
    $registry = isolationBindSpaces($alpha, $beta);
    $alpha = $registry->get('alpha');

    (new SchemaFixtures)->migrate($alpha);

    expect(Schema::connection('space_alpha')->hasTable('chatom_messages'))->toBeTrue()
        ->and(Schema::connection('space_beta')->hasTable('chatom_messages'))->toBeFalse();
});

it('fails closed when the named connection is not declared', function (): void {
    $space = (new Space)->id('ghost')->tablePrefix('chatom')->connection('missing_tenant')->channelType('messaging');
    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, (new Space)->id('default')->channelType('messaging'));
    $registry = spaceRegistryFixture($registry, $space);
    app()->instance(SpaceRegistry::class, $registry);

    expect(fn () => (new SchemaFixtures)->migrate($space))
        ->toThrow(UnknownSpaceConnectionException::class, 'Unknown space database connection [missing_tenant].');
});

it('lets an explicit alias share the named connection and channel rows', function (): void {
    IsolatedSpaceDatabase::register('space_alpha');

    $alpha = (new Space)
        ->id('alpha')->tablePrefix('chatom')
        ->connection('space_alpha')
        ->channelType('messaging')
        ->models([
            'channel' => IsolationAlphaChannel::class,
            'member' => IsolationAlphaMember::class,
            'message' => IsolationAlphaMessage::class,
            'attachment' => IsolationAlphaAttachment::class,
        ]);
    $alias = (new Space)
        ->id('crm-alias')->tablePrefix('chatom')
        ->aliasOf('alpha')
        ->connection('space_alpha')
        ->channelType('messaging')
        ->models([
            'channel' => IsolationAlphaChannel::class,
            'member' => IsolationAlphaMember::class,
            'message' => IsolationAlphaMessage::class,
            'attachment' => IsolationAlphaAttachment::class,
        ]);

    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, (new Space)->id('default')->channelType('messaging'));
    $registry = spaceRegistryFixture($registry, $alpha);
    $registry = spaceRegistryFixture($registry, $alias);
    app()->instance(SpaceRegistry::class, $registry);
    $alpha = $registry->get('alpha');
    (new SchemaFixtures)->migrate($alpha);

    $sender = isolationSender();
    isolationSeat('alpha', $sender);

    $message = app(MessageService::class)->send(new SendMessageInput(
        channelId: 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb',
        sender: $sender,
        body: 'alias shared row',
        space: 'crm-alias',
    ));

    expect($message->getConnectionName())->toBe('space_alpha')
        ->and(IsolationAlphaMessage::query()->whereKey($message->getKey())->exists())->toBeTrue()
        ->and(DB::connection('space_alpha')->table('chatom_messages')->count())->toBe(1);
});

it('rejects a model that would write on a different connection than the space', function (): void {
    IsolatedSpaceDatabase::register('space_alpha');

    $space = (new Space)
        ->id('alpha')->tablePrefix('chatom')
        ->connection('space_alpha')
        ->channelType('messaging')
        ->models([
            'channel' => DefaultChannel::class,
            'member' => DefaultChannelMember::class,
            'message' => DefaultMessage::class,
        ]);

    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, (new Space)->id('default')->channelType('messaging'));
    $registry = spaceRegistryFixture($registry, $space);
    app()->instance(SpaceRegistry::class, $registry);
    $space = $registry->get('alpha');
    (new SchemaFixtures)->migrate($space);

    expect(fn () => app(ChannelRepository::class)->create(
        attributes: [
            'type' => 'messaging',
            'created_by_type' => 'user', 'created_by_id' => 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa',
        ],
        space: 'alpha',
    ))->toThrow(MixedConnectionException::class);
});

class IsolationAlphaChannel extends Channel
{
    use HasChatomSpace;

    protected string $chatomSpace = 'alpha';

    protected string $chatomEntity = 'channels';
}

class IsolationAlphaMember extends ChannelMember
{
    use HasChatomSpace;

    protected string $chatomSpace = 'alpha';

    protected string $chatomEntity = 'members';
}

class IsolationAlphaMessage extends Message
{
    use HasChatomSpace;

    protected string $chatomSpace = 'alpha';

    protected string $chatomEntity = 'messages';
}

class IsolationAlphaAttachment extends Attachment
{
    use HasChatomSpace;

    protected string $chatomSpace = 'alpha';

    protected string $chatomEntity = 'attachments';
}

class IsolationBetaChannel extends Channel
{
    use HasChatomSpace;

    protected string $chatomSpace = 'beta';

    protected string $chatomEntity = 'channels';
}

class IsolationBetaMember extends ChannelMember
{
    use HasChatomSpace;

    protected string $chatomSpace = 'beta';

    protected string $chatomEntity = 'members';
}

class IsolationBetaMessage extends Message
{
    use HasChatomSpace;

    protected string $chatomSpace = 'beta';

    protected string $chatomEntity = 'messages';
}

class IsolationBetaAttachment extends Attachment
{
    use HasChatomSpace;

    protected string $chatomSpace = 'beta';

    protected string $chatomEntity = 'attachments';
}
