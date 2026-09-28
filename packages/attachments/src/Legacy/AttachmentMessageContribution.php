<?php

declare(strict_types=1);

namespace Chatom\Attachments\Legacy;

use Chatom\Attachments\Data\AttachmentData;
use Chatom\Attachments\Enums\MediaState;
use Chatom\Attachments\Internal\Http\Resources\AttachmentResource;
use Chatom\Attachments\Models\Attachment;
use Chatom\Capabilities\CapabilityRegistry;
use Chatom\Capabilities\Enums\Capability;
use Chatom\Messages\Models\Message;
use Chatom\Plugins\Legacy\MessageContribution;
use Chatom\Spaces\Space;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\MissingValue;

/** @internal Temporary seam; replaced by the plugin registrar. */
final readonly class AttachmentMessageContribution implements MessageContribution
{
    public function __construct(private CapabilityRegistry $capabilities) {}

    public function key(): string
    {
        return 'attachments';
    }

    public function contentKey(): string
    {
        return 'attachments';
    }

    public function sendRules(): array
    {
        return [
            'attachments' => ['sometimes', 'array'],
            'attachments.*.type' => ['required', 'string'],
            'attachments.*.url' => ['required', 'string'],
            'attachments.*.size_bytes' => ['required', 'integer', 'min:0'],
            'attachments.*.name' => ['sometimes', 'nullable', 'string'],
            'attachments.*.meta' => ['sometimes', 'array'],
        ];
    }

    /** @param array<string,mixed> $validated
     * @return list<AttachmentData>
     */
    public function fromValidated(array $validated): array
    {
        return array_map(AttachmentData::from(...), array_values($validated['attachments'] ?? []));
    }

    public function eagerLoads(Space $space): array
    {
        return $this->capabilities->forSpace($space->getId())->allowsRead(Capability::Attachments) ? ['attachments'] : [];
    }

    public function resourceFields(Message $message, Request $request): array
    {
        return ['attachments' => AttachmentResource::collection($message->relationLoaded('attachments') ? $message->getRelation('attachments') : new MissingValue)];
    }

    public function viewFields(Message $message): array
    {
        if (! $message->relationLoaded('attachments')) {
            return ['attachments' => []];
        }

        return ['attachments' => $message->getRelation('attachments')
            ->map(static function (Attachment $attachment): array {
                $finalized = $attachment->state === MediaState::Finalized;

                return [
                    'type' => $attachment->type->value,
                    'url' => $finalized ? $attachment->url : (string) $attachment->getKey(),
                    'size_bytes' => (int) $attachment->size_bytes,
                    'name' => $attachment->name,
                    'meta' => $attachment->meta ?? [],
                ];
            })
            ->values()
            ->all()];
    }
}
