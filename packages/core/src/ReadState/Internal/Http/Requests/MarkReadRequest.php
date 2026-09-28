<?php

declare(strict_types=1);

namespace Chatom\ReadState\Internal\Http\Requests;

use Chatom\Http\Requests\ChatomFormRequest;

/**
 * Validates a mark-read request. An optional up_to message id advances the
 * cursor to a specific message; absent, the channel's latest is used.
 */
final class MarkReadRequest extends ChatomFormRequest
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
            'up_to' => ['sometimes', 'nullable', 'string'],
        ];
    }

    public function upToMessageId(): ?string
    {
        /** @var string|null $upTo */
        $upTo = $this->validated('up_to');

        return $upTo;
    }
}
