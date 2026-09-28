<?php

declare(strict_types=1);

namespace Chatom\Members\Internal\Http\Requests;

use Chatom\Http\Requests\ChatomFormRequest;
use Chatom\Members\Enums\MemberRole;
use Illuminate\Validation\Rules\Enum;

/**
 * Validates adding a member to a channel: the target actor identifier and their initial
 * role.
 */
final class AddMemberRequest extends ChatomFormRequest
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
            'user_id' => ['required', 'string'],
            'role' => ['sometimes', new Enum(MemberRole::class)],
        ];
    }

    public function targetUserId(): string
    {
        /** @var string $userId */
        $userId = $this->validated('user_id');

        return $userId;
    }

    public function role(): MemberRole
    {
        /** @var string|null $role */
        $role = $this->validated('role');

        return $role !== null ? MemberRole::from($role) : MemberRole::Member;
    }
}
