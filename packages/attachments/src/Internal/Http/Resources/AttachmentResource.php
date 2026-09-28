<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Http\Resources;

use Chatom\Attachments\Data\AttachmentData;
use Chatom\Attachments\Enums\MediaState;
use Chatom\Attachments\Models\Attachment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The API shape of a stored attachment's metadata (F3). Read-only transformation —
 * the binary stays behind the StorageDriver; only the resolved url, type and size
 * (plus the upload-validated meta, e.g. duration_ms) travel back. The client echoes
 * this shape into `attachments[]` when sending a message.
 *
 * It serves BOTH sides of the attachment lifecycle: an AttachmentData value object
 * (the upload response the client echoes on send) and a persisted Attachment model
 * (a message read-back's eager-loaded attachments[]). Both carry the same fields,
 * so the resource normalises them to one shape.
 *
 * @mixin AttachmentData
 */
final class AttachmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $attachment = $this->resource;

        if ($attachment instanceof Attachment) {
            $finalized = $attachment->state === MediaState::Finalized;
            $body = [
                'type' => $attachment->type->value,
                'url' => $finalized ? $attachment->url : (string) $attachment->getKey(),
                'size_bytes' => (int) $attachment->size_bytes,
                'name' => $attachment->name,
                'meta' => $attachment->meta ?? [],
            ];

            if (! $finalized) {
                $body['id'] = (string) $attachment->getKey();
                $body['state'] = $attachment->state->value;
            }

            return $body;
        }

        /** @var AttachmentData $attachment */
        return [
            'type' => $attachment->type->value,
            'url' => $attachment->url,
            'size_bytes' => $attachment->sizeBytes,
            'name' => $attachment->name,
            'meta' => $attachment->meta,
        ];
    }
}
