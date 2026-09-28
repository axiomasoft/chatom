<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Http\Requests;

use Chatom\Http\Requests\ChatomFormRequest;

/**
 * Validates a create-channel payload. The creator is the resolved actor (request
 * attribute), not a body field, so it cannot be spoofed.
 */
final class CreateChannelRequest extends ChatomFormRequest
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
            'type' => ['required', 'string'],
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'space' => ['sometimes', 'nullable', 'string'],
            'member_ids' => ['sometimes', 'array'],
            'member_ids.*' => ['string'],
            'settings' => ['sometimes', 'array'],
            'extra_data' => ['sometimes', 'array'],
        ];
    }

    /**
     * @return array<int, string>
     */
    public function memberIds(): array
    {
        /** @var array<int, string> $members */
        $members = $this->validated('member_ids', []);

        return array_values($members);
    }

    /**
     * @return array<string, mixed>
     */
    public function settingsPayload(): array
    {
        /** @var array<string, mixed> $settings */
        $settings = $this->validated('settings', []);

        return $settings;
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
