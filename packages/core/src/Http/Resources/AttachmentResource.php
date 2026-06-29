<?php

declare(strict_types=1);

namespace Chatom\Http\Resources;

use Chatom\Data\Attachments\AttachmentData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The API shape of a stored attachment's metadata (F3). Read-only transformation
 * of an AttachmentData value object — the binary stays behind the StorageDriver;
 * only the resolved url, type and size travel back. The client echoes this shape
 * into `attachments[]` when sending a message.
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
        /** @var AttachmentData $attachment */
        $attachment = $this->resource;

        return [
            'type' => $attachment->type->value,
            'url' => $attachment->url,
            'size_bytes' => $attachment->sizeBytes,
            'name' => $attachment->name,
            'meta' => $attachment->meta,
        ];
    }
}
