<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Http\Requests;

use Chatom\Http\Internal\Requests\Concerns\ReadsExpectedRevision;
use Chatom\Http\Requests\ChatomFormRequest;

/** Requires the observed channel revision for archive, unarchive and delete. */
final class ChannelRevisionRequest extends ChatomFormRequest
{
    use ReadsExpectedRevision;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['revision' => ['required', 'integer', 'min:1']];
    }
}
