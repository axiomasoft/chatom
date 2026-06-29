<?php

declare(strict_types=1);

namespace Chatom\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates an emoji reaction payload. The actor and the message come from the
 * resolved request attribute and the route; only the emoji travels in the body.
 */
final class AddReactionRequest extends FormRequest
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
            'emoji' => ['required', 'string', 'max:64'],
        ];
    }

    public function emoji(): string
    {
        /** @var string $emoji */
        $emoji = $this->validated('emoji');

        return $emoji;
    }
}
