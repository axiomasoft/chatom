<?php

declare(strict_types=1);

namespace Chatom\Attachments\Legacy\Internal;

use Chatom\Attachments\Data\AttachmentData;
use Chatom\Attachments\Internal\Http\Resources\AttachmentResource;
use Chatom\Attachments\Internal\Views\AttachmentViewMapper;
use Chatom\Capabilities\Contracts\Capabilities;
use Chatom\Capabilities\Enums\Capability;
use Chatom\Messages\Contracts\MessageContributor;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\MissingValue;

/** @internal Temporary seam; replaced by the plugin registrar. */
final readonly class AttachmentMessageContribution implements MessageContributor
{
    public function __construct(private Capabilities $capabilities) {}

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
        return $this->capabilities->enabled(SpaceId::from($space->getId()), Capability::Attachments) ? ['attachments'] : [];
    }

    public function resourceFields(Message $message, Request $request): array
    {
        return ['attachments' => AttachmentResource::collection($message->relationLoaded('attachments') ? $message->getRelation('attachments') : new MissingValue)];
    }

    public function viewFields(Message $message): array
    {
        if (! $message->relationLoaded('attachments')) {
            return [];
        }

        return ['attachments' => $message->getRelation('attachments')
            ->map(AttachmentViewMapper::map(...))
            ->values()
            ->all()];
    }
}
