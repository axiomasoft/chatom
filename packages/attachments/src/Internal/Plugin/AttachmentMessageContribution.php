<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Plugin;

use Chatom\Attachments\Data\AttachmentData;
use Chatom\Messages\Contracts\MessageContributor;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Space;
use Illuminate\Http\Request;
use TypeError;

/** @internal */
final readonly class AttachmentMessageContribution implements MessageContributor
{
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

    /** The files of a message come from the core hydration through AttachmentFileSource, not from a relation. */
    public function eagerLoads(Space $space): array
    {
        return [];
    }

    public function resourceFields(Message $message, Request $request): array
    {
        return [];
    }

    public function viewFields(Message $message): array
    {
        return [];
    }
}
