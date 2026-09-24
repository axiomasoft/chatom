<?php

declare(strict_types=1);

namespace Chatom\Services\Attachments;

use Chatom\ChatManager;
use Chatom\Contracts\Attachments\AttachmentProbe;
use Chatom\Contracts\Chatable;
use Chatom\Enums\Attachments\AttachmentType;
use Chatom\Enums\Attachments\MediaState;
use Chatom\Exceptions\Attachments\AttachmentTooLargeException;
use Chatom\Exceptions\Messages\MessageRejectedException;
use Chatom\Models\Attachments\Attachment;
use Chatom\Models\Channels\Channel;
use Chatom\Operations\ActorIdentity;
use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Chatom\Support\PanelTransaction;
use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Throwable;

/**
 * Stores an upload behind the StorageDriver and returns its metadata (F3). The
 * binary lives behind the driver; only the resolved url, type and size travel
 * back so a client can later attach it to a message via `attachments[]`.
 *
 * Validation here mirrors the ValidateAttachments send-pipe — same per-panel
 * config keys (attachments.allowed_types / attachments.max_size) and the same
 * exceptions/codes — so an upload that succeeds cannot be rejected at send time
 * for type or size. A read-only evaluator over the panel settings plus the
 * storage driver; it persists no domain entity.
 */
final readonly class AttachmentService
{
    public function __construct(
        private ChatManager $manager,
        private PanelRegistry $panels,
        private AttachmentProbe $probe,
    ) {}

    /**
     * Validate the upload against the channel's panel settings, store the binary
     * via the (panel-aware) StorageDriver and return its metadata. The type is
     * inferred from the file's MIME; the stored path is namespaced per panel and
     * channel (the driver owns the collision-resistant filename).
     */
    public function upload(Channel $channel, UploadedFile $file, ?string $panel = null, ?Chatable $actor = null): Attachment
    {
        $resolved = $this->panels->get($panel ?? 'default');
        $serverMime = $this->serverMime(file: $file);
        $this->assertNotSpoofed(file: $file, serverMime: $serverMime);

        $type = $this->typeFromMime(mime: $serverMime);
        $sizeBytes = (int) $file->getSize();

        $this->assertTypeAllowed(type: $type, panel: $resolved);
        $this->assertWithinSizeLimit(type: $type, sizeBytes: $sizeBytes, panel: $resolved);

        $directory = $this->pathFor(channel: $channel, panel: $resolved);
        $url = $this->manager
            ->storageDriver($resolved->driverOverride('storage'))
            ->store($file, $directory);

        $identity = $actor instanceof Chatable ? ActorIdentity::from($actor) : null;
        $state = MediaState::Validated;
        $meta = [];

        try {
            $meta = $this->probe->enrich(file: $file, type: $type, meta: []);
        } catch (Throwable) {
            $state = MediaState::Failed;
        }

        /** @var class-string<Attachment> $class */
        $class = $resolved->model('attachment');
        $row = new $class;
        PanelTransaction::assertSame(panel: $resolved, model: $row);

        $row->fill([
            'message_id' => null,
            'type' => $type,
            'url' => $url,
            'size_bytes' => $sizeBytes,
            'name' => $this->displayName(file: $file),
            'meta' => $meta === [] ? null : $meta,
            'state' => $state,
            'storage_key' => $url,
            'actor_namespace' => $identity?->namespace,
            'actor_id' => $identity?->id,
        ]);
        $row->save();

        if ($state === MediaState::Failed) {
            throw new MessageRejectedException(reason: 'media_probe_failed');
        }

        return $row;
    }

    /**
     * Map the file's MIME type to an AttachmentType: image/* -> Image, video/* ->
     * Video, audio/* -> Voice, anything else -> Document.
     */
    private function serverMime(UploadedFile $file): string
    {
        $path = $file->getRealPath();

        if (! is_string($path) || $path === '') {
            return 'application/octet-stream';
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);

        return is_string($mime) && $mime !== '' ? $mime : 'application/octet-stream';
    }

    private function assertNotSpoofed(UploadedFile $file, string $serverMime): void
    {
        $client = strtolower((string) $file->getClientMimeType());

        if (str_starts_with($client, 'image/') && ! str_starts_with($serverMime, 'image/')) {
            throw new MessageRejectedException(reason: 'attachment_mime_spoofed');
        }
    }

    private function typeFromMime(string $mime): AttachmentType
    {
        return match (true) {
            str_starts_with($mime, 'image/') => AttachmentType::Image,
            str_starts_with($mime, 'video/') => AttachmentType::Video,
            str_starts_with($mime, 'audio/') => AttachmentType::Voice,
            default => AttachmentType::Document,
        };
    }

    /**
     * Reject a type outside the panel's allow-list (empty list = allow all). Same
     * code (attachment_type_not_allowed) the send pipe raises.
     */
    private function assertTypeAllowed(AttachmentType $type, Panel $panel): void
    {
        /** @var array<int, string> $allowed */
        $allowed = $panel->settingValue('attachments.allowed_types', []);

        if ($allowed !== [] && ! in_array($type->value, $allowed, strict: true)) {
            throw new MessageRejectedException(reason: 'attachment_type_not_allowed');
        }
    }

    /**
     * Reject an oversized upload against the per-type ceiling (0/unset = unbounded).
     * Same exception the send pipe raises, carrying both limits for the 413 body.
     */
    private function assertWithinSizeLimit(AttachmentType $type, int $sizeBytes, Panel $panel): void
    {
        $maxBytes = $this->maxBytes(type: $type->value, panel: $panel);

        if ($maxBytes > 0 && $sizeBytes > $maxBytes) {
            throw new AttachmentTooLargeException(maxBytes: $maxBytes, actualBytes: $sizeBytes);
        }
    }

    /**
     * The per-type byte ceiling, falling back to the global default. A zero or
     * unset limit means "unbounded" (mirrors ValidateAttachments).
     */
    private function maxBytes(string $type, Panel $panel): int
    {
        /** @var array<string, int> $perType */
        $perType = $panel->settingValue('attachments.max_size', []);

        return (int) ($perType[$type] ?? $perType['default'] ?? 0);
    }

    /**
     * The storage directory prefix for an upload: namespaced per panel and channel
     * so binaries stay separable. The StorageDriver appends its own collision-
     * resistant filename (keeping the original extension) under this prefix.
     */
    private function pathFor(Channel $channel, Panel $panel): string
    {
        return "chatom/{$this->panelSegment($panel)}/{$channel->getKey()}";
    }

    private function panelSegment(Panel $panel): string
    {
        $segment = Str::slug($panel->getId());

        return $segment === '' ? 'default' : $segment;
    }

    /**
     * Display name is metadata only. Path separators never become a storage key.
     */
    private function displayName(UploadedFile $file): string
    {
        $name = str_replace(['\\', "\0"], '/', $file->getClientOriginalName());
        $base = basename($name);

        return $base === '' || $base === '.' || $base === '..' ? 'upload' : $base;
    }
}
