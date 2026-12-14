<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Attachments\Data\AttachmentData;
use Chatom\Attachments\Enums\MediaState;
use Chatom\Attachments\Exceptions\AttachmentsDisabledException;
use Chatom\Attachments\Internal\Services\AttachmentService;
use Chatom\Attachments\Models\Attachment;
use Chatom\Capabilities\Contracts\Capabilities;
use Chatom\Channels\Data\ChannelId;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Chatom\Storage\Enums\MediaKind;
use Chatom\Testkit\SchemaFixtures;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaAttachment;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaChannel;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaMember;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaMessage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Files stay in their space. A space with tables of its own (prefix "alpha_chat", the default connection) that
 * binds no attachment model of its own would inherit the configured model, whose table belongs to the default space.
 * The attachments capability is therefore not offered there: a send with files is refused and no row of the default
 * space changes. A space that binds its own model (chatom:make-space) keeps files, in its own table.
 */
uses(DatabaseMigrations::class);

const ASB_SENDER = '0199e7a2-6c1e-7b3a-9f4e-2d5c8a1b3e01';

/** The "alpha" space on the default connection; it binds an attachment model only when asked to. */
final class AsbAlphaSpace extends ChatSpaceProvider
{
    public static bool $boundAttachments = false;

    public function space(Space $space): Space
    {
        $models = ['channel' => AlphaChannel::class, 'member' => AlphaMember::class, 'message' => AlphaMessage::class];

        if (self::$boundAttachments) {
            $models['attachment'] = AlphaAttachment::class;
        }

        return $space->id('alpha')->idStrategy('uuid7')->tablePrefix('alpha_chat')->channelType('messaging')
            ->features(['attachments' => true])->models($models);
    }
}

afterEach(function (): void {
    AsbAlphaSpace::$boundAttachments = false;
    // The Testbench teardown compiles the definitions again: leave it the default space set.
    ChatomConfig::set('chatom.spaces', []);
});

/** Compiles the definitions with the alpha space, migrates it and seats the sender in its channel. */
function asbAlpha(bool $boundAttachments): AlphaChannel
{
    AsbAlphaSpace::$boundAttachments = $boundAttachments;
    ChatomConfig::set('chatom.spaces', [AsbAlphaSpace::class]);
    (new SchemaFixtures)->migrate(app(RuntimeDefinitions::class)->spaces->get('alpha'));

    $channel = AlphaChannel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => ASB_SENDER]);
    AlphaMember::query()->create([
        'channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => ASB_SENDER,
        'channel_role' => MemberRole::Owner, 'joined_at' => now(), 'notifications' => true,
    ]);

    return $channel;
}

function asbSender(): Actor
{
    return new class implements Actor
    {
        public function getChatomId(): string
        {
            return ASB_SENDER;
        }

        public function getChatomName(): string
        {
            return 'Sender';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

/**
 * A validated upload of the sender, stored through the given model, as the upload endpoint of the space stores it.
 *
 * @param  class-string<Attachment>  $model
 */
function asbStaged(string $model, AlphaChannel $channel): AttachmentData
{
    /** @var Model $row */
    $row = $model::query()->create([
        'message_id' => null, 'channel_id' => (string) $channel->getKey(), 'actor_type' => 'user', 'actor_id' => ASB_SENDER,
        'state' => MediaState::Validated, 'storage_key' => 'alpha/a.pdf', 'url' => 'staging',
        'type' => MediaKind::Document, 'size_bytes' => 10, 'name' => 'a.pdf',
    ]);

    return new AttachmentData(type: MediaKind::Document, url: (string) $row->getKey(), sizeBytes: 10, name: 'a.pdf');
}

function asbSend(AlphaChannel $channel, AttachmentData $file): void
{
    app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(), sender: asbSender(), body: 'with a file', space: 'alpha',
        contributions: ['attachments' => [$file]],
    ));
}

it('refuses files in a space without an attachment model of its own and leaves the default space untouched', function (): void {
    $channel = asbAlpha(boundAttachments: false);

    // Without a model of its own the space resolves the configured one: its upload lands in the default table.
    $stage = static fn (): AttachmentData => asbStaged(app(RuntimeDefinitions::class)->spaces->get('alpha')->model('attachment'), $channel);

    try {
        // pgsql aborts the test transaction on a failed insert; a savepoint keeps it usable for the assertion below.
        $file = DB::getDriverName() === 'pgsql' ? DB::transaction($stage) : $stage();
    } catch (QueryException) {
        // A foreign-key engine (pgsql, mysql) refuses the staging row of an alpha channel in the default table already.
        expect(DB::table('chatom_attachments')->count())->toBe(0);

        return;
    }

    $refused = null;

    try {
        asbSend($channel, $file);
    } catch (AttachmentsDisabledException $exception) {
        $refused = $exception;
    }

    expect(DB::table('chatom_attachments')->whereNotNull('message_id')->count())->toBe(0)
        ->and(DB::table('alpha_chat_messages')->count())->toBe(0)
        ->and($refused)->toBeInstanceOf(AttachmentsDisabledException::class)
        ->and(app(Capabilities::class)->enabled(SpaceId::from('alpha'), 'attachments'))->toBeFalse()
        ->and(app(Capabilities::class)->enabled(SpaceId::from('default'), 'attachments'))->toBeTrue();
});

it('refuses an upload in a space without an attachment model of its own', function (): void {
    $channel = asbAlpha(boundAttachments: false);

    expect(fn () => app(AttachmentService::class)->uploadToChannel(ChannelId::from((string) $channel->getKey()), UploadedFile::fake()->create('a.pdf', 1, 'application/pdf'), 'alpha', asbSender()))
        ->toThrow(AttachmentsDisabledException::class)
        ->and(DB::table('chatom_attachments')->count())->toBe(0);
});

it('keeps files in the own table of a space that binds its attachment model', function (): void {
    $channel = asbAlpha(boundAttachments: true);

    asbSend($channel, asbStaged(AlphaAttachment::class, $channel));

    expect(app(Capabilities::class)->enabled(SpaceId::from('alpha'), 'attachments'))->toBeTrue()
        ->and(DB::table('alpha_chat_attachments')->whereNotNull('message_id')->count())->toBe(1)
        ->and(DB::table('chatom_attachments')->count())->toBe(0);
});
