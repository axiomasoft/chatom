<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Attachments\Enums\MediaState;
use Chatom\Attachments\Exceptions\AttachmentsDisabledException;
use Chatom\Attachments\Exceptions\AttachmentTooLargeException;
use Chatom\Attachments\Internal\Settings\AttachmentSettings;
use Chatom\Attachments\Internal\Support\StoredValue;
use Chatom\Attachments\Models\Attachment;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Capabilities\Contracts\Capabilities;
use Chatom\Channels\Contracts\ChannelSnapshotReader;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Models\Channel;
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
use finfo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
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
    ) {}

    /**
     * Validate the upload against the channel's space settings, store the binary
     * via the (space-aware) StorageDriver and return its metadata. The type is
     * inferred from the file's MIME; the stored path is namespaced per space and
     * channel, with the staging row's opaque ID as its final segment.
     */
    /** @deprecated Host-only model adapter. First-party callers use uploadToChannel. */
    public function upload(Channel $channel, UploadedFile $file, ?string $space = null, ?Actor $actor = null): Attachment
    {
        resolve(SpaceTransactions::class)->assertSame(SpaceId::from($space ?? 'default'), $channel);

        return $this->uploadToChannel(ChannelId::from(StoredValue::string($channel->getKey())), $file, $space, $actor);
    }

    public function uploadToChannel(ChannelId $channel, UploadedFile $file, ?string $space = null, ?Actor $actor = null): Attachment
    {
        if (! $actor instanceof Actor) {
            throw new MessageRejectedException(reason: RejectionCode::AttachmentOwnerRequired);
        }

        $spaceId = SpaceId::from($space ?? 'default');
        $resolved = $this->spaces->get($spaceId);

        if (! $resolved->featureEnabled('attachments') || ! resolve(Capabilities::class)->enabled($spaceId, 'attachments')) {
            throw AttachmentsDisabledException::forSpace($resolved->getId());
        }

        $this->authorization->authorize($this->actors->refOf($actor), ChannelAction::SendMessage, $channel, $spaceId);

        if (resolve(ChannelSnapshotReader::class)->find($spaceId, $channel) === null) {
            throw ChannelNotFoundException::forMessage('Unknown attachment channel.');
        }
        $prefix = $this->pathFor(channel: $channel, space: $resolved);
        $serverMime = $this->serverMime(file: $file);
        $this->assertNotSpoofed(file: $file, serverMime: $serverMime);

        $type = $this->typeFromMime(mime: $serverMime);
        $sizeBytes = (int) $file->getSize();

        $this->assertTypeAllowed(type: $type, space: $resolved);
        $this->assertWithinSizeLimit(type: $type, sizeBytes: $sizeBytes, space: $resolved);

        $driverName = $resolved->driverOverride('storage') ?? $this->drivers->storage;
        $driver = $this->manager->storageDriver($driverName);

        if (! $driver instanceof AddressableStorageDriver) {
            throw new MessageRejectedException(reason: RejectionCode::AttachmentStorageNotAddressable);
        }

        // The staging row must commit before bytes are written. An enclosing
        // transaction could roll that row back after the driver persisted bytes.
        if (resolve(SpaceTransactions::class)->connection($spaceId)->transactionLevel() > 0) {
            throw new MessageRejectedException(reason: RejectionCode::AttachmentUploadInTransaction);
        }

        $identity = $this->actors->refOf($actor);

        /** @var class-string<Attachment> $class */
        $class = $resolved->model('attachment');
        $row = new $class;
        resolve(SpaceTransactions::class)->assertSame(space: $spaceId, model: $row);

        $row->fill([
            'message_id' => null,
            'type' => $type,
            'url' => 'staging',
            'size_bytes' => $sizeBytes,
            'name' => $this->displayName(file: $file),
            'meta' => null,
            'state' => MediaState::Staging,
            'channel_id' => $channel->value,
            'storage_driver' => $driverName,
            'actor_type' => $identity->type,
            'actor_id' => $identity->id,
        ]);
        $row->save();

        $token = StoredValue::string($row->getKey());
        $key = $prefix.'/'.$token;
        $row->fill(['url' => $token, 'storage_key' => $key]);
        $row->save();

        try {
            return resolve(SpaceTransactions::class)->run($spaceId, function () use ($row, $driver, $file, $key, $type): Attachment {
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
                resolve(SpaceTransactions::class)->run($spaceId, function () use ($row, $driver): void {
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

    private function assertNotSpoofed(UploadedFile $file, string $serverMime): void
    {
        $client = strtolower($file->getClientMimeType());

        if (str_starts_with($client, 'image/') && ! str_starts_with($serverMime, 'image/')) {
            throw new MessageRejectedException(reason: RejectionCode::AttachmentMimeSpoofed);
        }
    }

    private function typeFromMime(string $mime): MediaKind
    {
        return match (true) {
            str_starts_with($mime, 'image/') => MediaKind::Image,
            str_starts_with($mime, 'video/') => MediaKind::Video,
            str_starts_with($mime, 'audio/') => MediaKind::Voice,
            default => MediaKind::Document,
        };
    }

    /**
     * Reject a type outside the space's allow-list (empty list = allow all). Same
     * code (attachment_type_not_allowed) the send pipe raises.
     */
    private function assertTypeAllowed(MediaKind $type, Space $space): void
    {
        /** @var array<int, string> $allowed */
        $allowed = $this->settings->allowedTypesFor($space->settingValue('attachments.allowed_types'), $space->getId());

        if ($allowed !== [] && ! in_array($type->value, $allowed, strict: true)) {
            throw new MessageRejectedException(reason: RejectionCode::AttachmentTypeNotAllowed);
        }
    }

    /**
     * Reject an oversized upload against the per-type ceiling (explicit unsafe flag lifts the bound).
     * Same exception the send pipe raises, carrying both limits for the 413 body.
     */
    private function assertWithinSizeLimit(MediaKind $type, int $sizeBytes, Space $space): void
    {
        $maxBytes = $this->maxBytes(type: $type->value, space: $space);

        if ($maxBytes !== null && $sizeBytes > $maxBytes) {
            throw new AttachmentTooLargeException(maxBytes: $maxBytes, actualBytes: $sizeBytes);
        }
    }

    /**
     * The per-type byte ceiling, falling back to the global default. Only the explicit unsafe flag removes the bound (mirrors ValidateAttachments).
     */
    private function maxBytes(string $type, Space $space): ?int
    {
        return $this->settings->maxSizeFor($space->settingValue('attachments.max_size'), $type, $space->getId());
    }

    /**
     * The storage directory prefix for an upload: namespaced per space and channel
     * so binaries stay separable. The caller appends the opaque staging row ID.
     */
    private function pathFor(ChannelId $channel, Space $space): string
    {
        $slug = Str::slug($space->getId());
        $segment = $slug !== '' && $slug !== '0' ? $slug : 'default';
        $channelId = $channel->value;
        foreach ([$segment, $channelId] as $key) {
            if (preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $key) !== 1) {
                throw new MessageRejectedException(reason: RejectionCode::AttachmentStorageKeyInvalid);
            }
        }

        return "chatom/{$segment}/{$channelId}";
    }

    /**
     * Display name is metadata only. Path separators never become a storage key.
     */
    private function displayName(UploadedFile $file): string
    {
        $name = str_replace(['\\', "\0"], '/', $file->getClientOriginalName());
        $base = basename($name);

        return in_array($base, ['', '.', '..'], true) ? 'upload' : $base;
    }
}
