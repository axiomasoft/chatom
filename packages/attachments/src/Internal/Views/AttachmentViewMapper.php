<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Views;

use Chatom\Attachments\Enums\MediaState;
use Chatom\Attachments\Models\Attachment;

final class AttachmentViewMapper
{
    /** @return array<string, mixed> */
    public static function map(Attachment $attachment): array
    {
        $finalized = $attachment->state === MediaState::Finalized;
        $fields = [
            'type' => $attachment->type->value,
            'url' => $finalized ? $attachment->url : (string) $attachment->getKey(),
            'size_bytes' => (int) $attachment->size_bytes,
            'name' => $attachment->name,
            'meta' => $attachment->meta ?? [],
        ];

        if (! $finalized) {
            $fields['id'] = (string) $attachment->getKey();
            $fields['state'] = $attachment->state->value;
        }

        return $fields;
    }
}
