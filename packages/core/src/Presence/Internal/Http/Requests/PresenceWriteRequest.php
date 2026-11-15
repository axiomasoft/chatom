<?php

declare(strict_types=1);

namespace Chatom\Presence\Internal\Http\Requests;

use Chatom\Http\Requests\ChatomFormRequest;

final class PresenceWriteRequest extends ChatomFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }
}
