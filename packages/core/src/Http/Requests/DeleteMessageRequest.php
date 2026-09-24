<?php

declare(strict_types=1);

namespace Chatom\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Requires the observed message revision for a delete transition. */
final class DeleteMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'revision' => ['required', 'integer', 'min:1'],
            'scope' => ['sometimes', 'string', 'in:self,everyone'],
        ];
    }

    public function expectedRevision(): int
    {
        return (int) $this->validated('revision');
    }
}
