<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Http\Requests;

use Chatom\Http\Requests\ChatomFormRequest;

/**
 * Validates an extension action payload (Slice 6a). The actor and the target come
 * from the resolved request attribute and the route ({message}/{instance}); only
 * the action contract travels in the body: a stable `action_id` (never a positional
 * index — the Telegram lesson), an opaque `value`, and a REQUIRED client-supplied
 * `idempotency_key` so a retried action never double-applies (the server dedups on
 * it; the optimistic UI reconciles its own echo by it).
 */
final class ExtensionActionRequest extends ChatomFormRequest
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
            'action_id' => ['required', 'string', 'max:64'],
            'value' => ['nullable'],
            'idempotency_key' => ['required', 'string', 'max:128'],
        ];
    }

    public function actionId(): string
    {
        /** @var string $actionId */
        $actionId = $this->validated('action_id');

        return $actionId;
    }

    public function value(): mixed
    {
        return $this->validated('value');
    }

    public function idempotencyKey(): string
    {
        /** @var string $key */
        $key = $this->validated('idempotency_key');

        return $key;
    }
}
