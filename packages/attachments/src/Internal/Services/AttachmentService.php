<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Attachments\Enums\MediaState;
use Chatom\Attachments\Exceptions\AttachmentsDisabledException;
use Chatom\Attachments\Internal\Settings\AttachmentSettings;
use Chatom\Attachments\Internal\Support\AttachmentAllowance;
use Chatom\Attachments\Internal\Support\StoredValue;
use Chatom\Attachments\Models\Attachment;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Capabilities\Contracts\Capabilities;
use Chatom\Channels\Contracts\ChannelSnapshotReader;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Exceptions\ChannelArchivedException;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\ChatManager;
use Chatom\Configuration\Data\DriverSettings;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Chatom\Storage\Contracts\AddressableStorageDriver;
use Chatom\Storage\Contracts\MediaProbe;
use Chatom\Storage\Data\MediaProbeResult;
use Chatom\Storage\Enums\MediaKind;
use DateTimeImmutable;
use finfo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use Throwable;

/**
 * Reserves a durable staging row before writing bytes. The upload response
 * exposes its opaque row id as a send token; the storage locator stays private
 * until a same-actor, same-channel send finalizes the row.
 *
 * Validation here mirrors the ValidateAttachments send-pipe — same per-space
 * config keys (attachments.allowed_types / attachments.max_size) and the same
 * exceptions/codes — so an upload that succeeds cannot be rejected at send time
 * for type or size.
 */
#[Internal]
final readonly class AttachmentService
{
    public function __construct(
        private ChatManager $manager,
        private SpaceDefinitions $spaces,
        private MediaProbe $probes,
        private Authorizer $authorization,
        private ActorDirectory $actors,
        private AttachmentSettings $settings,
        private DriverSettings $drivers,
        private Capabilities $capabilities,
        private ChannelSnapshotReader $channels,
        private SpaceTransactions $transactions,
    ) {}

    /**
     * Validate the upload against the channel's space settings, store the binary
     * via the (space-aware) StorageDriver and return its metadata. The type is
     * inferred from the file's MIME; the stored path is namespaced per space and
     * channel, with a random opaque suffix independent of its row id.
     */
    public function uploadToChannel(ChannelId $channel, UploadedFile $file, ?string $space = null, ?Actor $actor = null): Attachment
    {
        if (! $actor instanceof Actor) {
            throw new MessageRejectedException(reason: RejectionCode::AttachmentOwnerRequired);
        }

        $spaceId = SpaceId::from($space ?? 'default');
        $resolved = $this->spaces->get($spaceId);

        if (! $resolved->featureEnabled('attachments') || ! $this->capabilities->enabled($spaceId, 'attachments')) {
            throw AttachmentsDisabledException::forSpace($resolved->getId());
        }

        $identity = $this->actors->refOf($actor);
        $this->authorization->authorize($identity, ChannelAction::SendMessage, $channel, $spaceId);

        $snapshot = $this->channels->find($spaceId, $channel);

        if (! $snapshot instanceof ChannelSnapshot) {
            throw ChannelNotFoundException::forMessage('Unknown attachment channel.');
        }

        if ($snapshot->archivedAt instanceof DateTimeImmutable) {
            throw ChannelArchivedException::forMessage('Attachment channel is archived.', ['channel_id' => $channel->value]);
        }
        $prefix = $this->pathFor(channel: $channel, space: $resolved);
        $serverMime = $this->serverMime(file: $file);
        $this->assertNotSpoofed(file: $file, serverMime: $serverMime);
        $this->assertNotDisallowedMime(file: $file, serverMime: $serverMime);

        $type = $this->typeFromMime(mime: $serverMime);
        $sizeBytes = (int) $file->getSize();

        AttachmentAllowance::assert($this->settings, $type->value, $sizeBytes, $resolved);

        $driverName = $resolved->driverOverride('storage') ?? $this->drivers->storage;
        $driver = $this->manager->storageDriver($driverName);

        if (! $driver instanceof AddressableStorageDriver) {
            throw new MessageRejectedException(reason: RejectionCode::AttachmentStorageNotAddressable);
        }

        // The staging row must commit before bytes are written. An enclosing
        // transaction could roll that row back after the driver persisted bytes.
        if ($this->transactions->connection($spaceId)->transactionLevel() > 0) {
            throw new MessageRejectedException(reason: RejectionCode::AttachmentUploadInTransaction);
        }

        /** @var class-string<Attachment> $class */
        $class = $resolved->model('attachment');
        $row = new $class;
        $this->transactions->assertSame(space: $spaceId, model: $row);

        $key = $prefix.'/'.bin2hex(random_bytes(24));
        $row->fill([
            'message_id' => null,
            'type' => $type,
            'url' => 'staging',
            'size_bytes' => $sizeBytes,
            'name' => $this->displayName(file: $file),
            'meta' => null,
            'state' => MediaState::Staging,
            'channel_id' => $channel->value,
            'storage_key' => $key,
            'storage_driver' => $driverName,
            'actor_type' => $identity->type,
            'actor_id' => $identity->id,
        ]);
        $row->save();

        $token = StoredValue::string($row->getKey());
        $row->fill(['url' => $token]);
        $row->save();

        try {
            return $this->transactions->run($spaceId, function () use ($row, $driver, $file, $key, $type): Attachment {
                $locked = $row->newQuery()->whereKey($row->getKey())->tap(static fn (Builder $query) => $query->getQuery()->lockForUpdate())->firstOrFail();

                if ($locked->state !== MediaState::Staging) {
                    throw new MessageRejectedException(reason: RejectionCode::AttachmentUploadExpired);
                }

                $driver->storeAt($file, $key);

                try {
                    $meta = $this->probes->probe($file, $type, new MediaProbeResult)->facts;
                } catch (Throwable) {
                    throw new MessageRejectedException(reason: RejectionCode::MediaProbeFailed);
                }

                $locked->fill([
                    'meta' => $meta === [] ? null : $meta,
                    'state' => MediaState::Validated,
                ]);
                $locked->save();

                return $locked;
            });
        } catch (Throwable $exception) {
            try {
                $this->transactions->run($spaceId, function () use ($row, $driver): void {
                    $locked = $row->newQuery()->whereKey($row->getKey())->tap(static fn (Builder $query) => $query->getQuery()->lockForUpdate())->first();

                    if (! $locked instanceof Attachment || $locked->state !== MediaState::Staging) {
                        return;
                    }

                    $locked->state = MediaState::Failed;
                    $locked->save();

                    if ($driver->delete((string) $locked->storage_key)) {
                        $locked->state = MediaState::Deleted;
                        $locked->save();
                    }
                });
            } catch (Throwable) {
                // The durable staging row remains available for the sweeper.
            }

            throw $exception;
        }
    }

    /**
     * Map the file's MIME type to an MediaKind: image/* -> Image, video/* ->
     * Video, audio/* -> Voice, anything else -> Document.
     */
    private function serverMime(UploadedFile $file): string
    {
        $path = $file->getRealPath();

        if (! is_string($path) || $path === '') {
            return 'application/octet-stream';
        }

        $mime = new finfo(FILEINFO_MIME_TYPE)->file($path);

        return is_string($mime) && $mime !== '' ? $mime : 'application/octet-stream';
    }

    /**
     * Explicit allowlist of safe raster image MIME types eligible for MediaKind::Image.
     * Excludes active/scriptable XML image formats such as image/svg+xml and image/svg.
     *
     * @var list<string>
     */
    private const array ALLOWED_IMAGE_MIMES = [
        'image/png',
        'image/jpeg',
        'image/gif',
        'image/webp',
        'image/avif',
    ];

    /**
     * Active/scriptable MIME types refused regardless of allowed attachment categories.
     *
     * @var list<string>
     */
    private const array DISALLOWED_MIMES = [
        'image/svg+xml',
        'image/svg',
        'text/html',
        'application/xhtml+xml',
    ];

    /**
     * Explicit allowlist of non-playlist audio MIME types eligible for MediaKind::Voice classification.
     * Excludes playlist MIMEs (audio/x-mpegurl, audio/mpegurl, audio/vnd.apple.mpegurl, audio/x-scpls)
     * so they never trigger voice media probing.
     *
     * @var list<string>
     */
    private const array ALLOWED_VOICE_MIMES = [
        'audio/ogg',
        'audio/opus',
        'audio/mpeg',
        'audio/mp3',
        'audio/mp4',
        'audio/x-m4a',
        'audio/mp4a-latm',
        'audio/webm',
        'audio/wav',
        'audio/x-wav',
        'audio/flac',
        'audio/x-flac',
        'audio/aac',
        'audio/x-aac',
        'audio/amr',
        'audio/3gpp',
        'audio/3gpp2',
        'audio/aiff',
        'audio/x-aiff',
        'audio/x-caf',
    ];

    private function assertNotSpoofed(UploadedFile $file, string $serverMime): void
    {
        $client = strtolower($file->getClientMimeType());
        $server = strtolower($serverMime);

        if (str_starts_with($client, 'image/')
            && ! in_array($client, self::DISALLOWED_MIMES, true)
            && ! in_array($server, self::ALLOWED_IMAGE_MIMES, true)) {
            throw new MessageRejectedException(reason: RejectionCode::AttachmentMimeSpoofed);
        }

        if (str_starts_with($client, 'audio/') && ! in_array($server, self::ALLOWED_VOICE_MIMES, true)) {
            throw new MessageRejectedException(reason: RejectionCode::AttachmentMimeSpoofed);
        }

        if (str_starts_with($client, 'video/') && ! str_starts_with($server, 'video/')) {
            throw new MessageRejectedException(reason: RejectionCode::AttachmentMimeSpoofed);
        }
    }

    private function assertNotDisallowedMime(UploadedFile $file, string $serverMime): void
    {
        $server = strtolower($serverMime);
        $client = strtolower($file->getClientMimeType());

        if (in_array($server, self::DISALLOWED_MIMES, true) || in_array($client, self::DISALLOWED_MIMES, true)) {
            throw new MessageRejectedException(reason: RejectionCode::AttachmentTypeNotAllowed);
        }
    }

    private function typeFromMime(string $mime): MediaKind
    {
        $normalized = strtolower($mime);

        return match (true) {
            in_array($normalized, self::ALLOWED_IMAGE_MIMES, true) => MediaKind::Image,
            str_starts_with($normalized, 'video/') => MediaKind::Video,
            in_array($normalized, self::ALLOWED_VOICE_MIMES, true) => MediaKind::Voice,
            default => MediaKind::Document,
        };
    }

    /**
     * The storage directory prefix for an upload: namespaced per space and channel
     * so binaries stay separable. The caller appends a random opaque suffix.
     */
    private function pathFor(ChannelId $channel, Space $space): string
    {
        $id = $space->getId();
        // Hex encodes the exact space id injectively. Slugs and fallback slugs
        // can collide (A/a, punctuation, or a raw id equal to another's hex).
        $segment = $id === 'default' || $id === '' ? 'default' : bin2hex($id);
        $channelId = $channel->value;
        foreach ([$segment, $channelId] as $key) {
            if (preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $key) !== 1) {
                throw new MessageRejectedException(reason: RejectionCode::AttachmentStorageKeyInvalid);
            }
        }

        return "chatom/{$segment}/{$channelId}";
    }

    /**
     * Display name is metadata only. Path separators never become a storage key, and ASCII
     * control characters or Unicode invisible/bidi format controls are stripped.
     */
    private function displayName(UploadedFile $file): string
    {
        $name = str_replace(['\\', "\0"], '/', $file->getClientOriginalName());
        $base = basename($name);
        $sanitized = preg_replace('/[\x00-\x1f\x7f]|\p{Cf}/u', '', $base);
        $clean = is_string($sanitized) ? trim($sanitized) : '';

        return in_array($clean, ['', '.', '..'], true) ? 'upload' : Str::substr($clean, 0, 255);
    }
}
