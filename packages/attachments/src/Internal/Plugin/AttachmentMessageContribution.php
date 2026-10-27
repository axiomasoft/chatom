<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Plugin;

use Chatom\Attachments\Data\AttachmentData;
use Chatom\Messages\Contracts\MessageContributor;
use Chatom\Messages\Contracts\MessageViewContributor;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use TypeError;

/** @internal */
final readonly class AttachmentMessageContribution implements MessageContributor, MessageViewContributor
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

    /** The files of a message come from the core hydration through AttachmentFileSource, so there is nothing to add.
     * The no-op accepts both host and value objects; first-party hydration selects MessageViewContributor.
     *
     * @param  list<object>  $messages
     */
    public function hydrate(Space|SpaceId $space, array $messages): array
    {
        return [];
    }
}
