<?php

declare(strict_types=1);

namespace Chatom\Http\Requests;

use Chatom\Data\Messages\EditMessageData;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates a message-edit payload and maps it to the EditMessageData command.
 */
final class EditMessageRequest extends FormRequest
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
            'body' => ['required', 'string'],
            'extra_data' => ['sometimes', 'nullable', 'array'],
        ];
    }

    public function toData(): EditMessageData
    {
        /** @var string $body */
        $body = $this->validated('body');

        /** @var array<string, mixed>|null $extra */
        $extra = $this->validated('extra_data');

        return new EditMessageData(body: $body, extraData: $extra);
    }
}
