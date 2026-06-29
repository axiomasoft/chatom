<?php

declare(strict_types=1);

namespace Chatom\Http\Requests;

use Chatom\Enums\Messages\MessageType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Enum;

/**
 * Validates a send-message payload before it reaches MessageController. The
 * channel and the sender are resolved from the route and the request attribute,
 * not the body — the body only carries message content.
 */
final class SendMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'body' => ['required_without:attachments', 'nullable', 'string'],
            'type' => ['sometimes', new Enum(MessageType::class)],
            'reply_to_id' => ['sometimes', 'nullable', 'string'],
            'parent_id' => ['sometimes', 'nullable', 'string'],
            'client_message_id' => ['sometimes', 'nullable', 'string'],
            'silent' => ['sometimes', 'boolean'],
            'mentions' => ['sometimes', 'array'],
            'mentions.*' => ['string'],
            'attachments' => ['sometimes', 'array'],
            'attachments.*.type' => ['required', 'string'],
            'attachments.*.url' => ['required', 'string'],
            'attachments.*.size_bytes' => ['required', 'integer', 'min:0'],
            'attachments.*.name' => ['sometimes', 'nullable', 'string'],
            'attachments.*.meta' => ['sometimes', 'array'],
            'extra_data' => ['sometimes', 'array'],
        ];
    }

    /**
     * @return array<int, string>
     */
    public function mentionIds(): array
    {
        /** @var array<int, string> $mentions */
        $mentions = $this->validated('mentions', []);

        return array_values($mentions);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function attachmentPayloads(): array
    {
        /** @var array<int, array<string, mixed>> $attachments */
        $attachments = $this->validated('attachments', []);

        return array_values($attachments);
    }

    /**
     * @return array<string, mixed>
     */
    public function extraDataPayload(): array
    {
        /** @var array<string, mixed> $extra */
        $extra = $this->validated('extra_data', []);

        return $extra;
    }
}
