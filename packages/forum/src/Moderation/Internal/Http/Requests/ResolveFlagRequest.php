<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Http\Requests;

use Chatom\Http\Requests\ChatomFormRequest;

final class ResolveFlagRequest extends ChatomFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }
}
