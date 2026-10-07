<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Http\Requests;

use Chatom\Forum\Internal\Support\StoredValue;
use Illuminate\Foundation\Http\FormRequest;

final class RestorePostRequest extends FormRequest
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
        return ['revision' => ['required', 'integer', 'min:1']];
    }

    public function expectedRevision(): int
    {
        return StoredValue::integer($this->validated('revision'));
    }
}
