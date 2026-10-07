<?php

declare(strict_types=1);

namespace Chatom\Attachments\Legacy\Internal;

use Chatom\Attachments\Data\AttachmentData;
use Chatom\Attachments\Internal\Http\Resources\AttachmentResource;
use Chatom\Attachments\Internal\Views\AttachmentViewMapper;
use Chatom\Attachments\Models\Attachment;
use Chatom\Capabilities\Contracts\Capabilities;
use Chatom\Messages\Contracts\MessageContributor;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\MissingValue;
use TypeError;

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
        $raw = $validated['attachments'] ?? [];

        if (! is_array($raw)) {
            throw new TypeError('Attachments must be an array.');
        }
        $items = [];
        foreach ($raw as $attributes) {
            if (! is_array($attributes)) {
                throw new TypeError('Attachment metadata must be an array.');
            }
            $fields = [];
            foreach ($attributes as $key => $value) {
                if (! is_string($key)) {
                    throw new TypeError('Attachment fields must have string keys.');
                }
                $fields[$key] = $value;
            }
            $items[] = AttachmentData::from($fields);
        }

        return $items;
    }

    public function eagerLoads(Space $space): array
    {
        return $this->capabilities->enabled(SpaceId::from($space->getId()), 'attachments') ? ['attachments'] : [];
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

        $attachments = $message->getRelation('attachments');

        if (! $attachments instanceof Collection) {
            throw new TypeError('Attachments relation must be an Eloquent collection.');
        }

        return ['attachments' => $attachments
            ->map(static function (Model $attachment): array {
                if (! $attachment instanceof Attachment) {
                    throw new TypeError('Invalid attachment relation member.');
                }

                return AttachmentViewMapper::map($attachment);
            })
            ->values()
            ->all()];
    }
}
