<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Pipeline;

use Chatom\Attachments\Data\AttachmentData;
use Chatom\Attachments\Exceptions\AttachmentsDisabledException;
use Chatom\Attachments\Exceptions\AttachmentTooLargeException;
use Chatom\Attachments\Internal\Settings\AttachmentSettings;
use Chatom\Capabilities\Contracts\Capabilities;
use Chatom\Capabilities\Enums\Capability;
use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Closure;

/**
 * Pipe 4 — validate each attachment against the configured allow-list and size
 * limits. Runs BEFORE PersistMessage and may reject: an unsupported type or an
 * oversized file. With no attachments it is a no-op. The allow-list and size
 * ceilings are per-space settings (space ?? global).
 */
final readonly class ValidateAttachments implements MessagePipe
{
    public function __construct(
        private SpaceDefinitions $spaces,
        private Capabilities $capabilities,
        private readonly AttachmentSettings $settings,
    ) {}

    public function handle(MessagePipeData $data, Closure $next): mixed
    {
        /** @var list<AttachmentData> $items */
        $items = $data->contributions()['attachments'] ?? [];

        if ($items === []) {
            return $next($data);
        }

        $space = $this->spaces->get(SpaceId::from($data->space() ?? 'default'));

        if (! $this->capabilities->enabled(SpaceId::from($space->getId()), Capability::Attachments)) {
            throw AttachmentsDisabledException::forSpace($space->getId());
        }

        foreach ($items as $attachment) {
            $this->validate(attachment: $attachment, space: $space);
        }

        return $next($data);
    }

    private function validate(AttachmentData $attachment, Space $space): void
    {
        /** @var array<int, string> $allowed */
        $allowed = $this->settings->allowedTypesFor($space->settingValue('attachments.allowed_types'), $space->getId());

        if ($allowed !== [] && ! in_array($attachment->type->value, $allowed, strict: true)) {
            throw new MessageRejectedException(reason: 'attachment_type_not_allowed');
        }

        $maxBytes = $this->maxBytes(type: $attachment->type->value, space: $space);

        if ($maxBytes !== null && $attachment->sizeBytes > $maxBytes) {
            throw new AttachmentTooLargeException(maxBytes: $maxBytes, actualBytes: $attachment->sizeBytes);
        }
    }

    /**
     * The per-type byte ceiling, falling back to the global default. Only the explicit unsafe flag removes the bound.
     */
    private function maxBytes(string $type, Space $space): ?int
    {
        return $this->settings->maxSizeFor($space->settingValue('attachments.max_size'), $type, $space->getId());
    }
}
