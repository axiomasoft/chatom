<?php

declare(strict_types=1);

namespace Chatom\Http\Requests;

use Chatom\Http\Requests\Concerns\ReadsExpectedRevision;

/** Requires the observed message revision for a delete transition. */
final class DeleteMessageRequest extends ChatomFormRequest
{
    use ReadsExpectedRevision;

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
}
