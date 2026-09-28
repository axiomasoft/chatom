<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

/**
 * Projects a staged payload down to the endpoint's data allowlist and always
 * drops viewer-private read state before bytes are signed.
 */
final class PayloadAudience
{
    /** @var list<string> */
    private const PRIVATE_KEYS = [
        'last_read_message_id',
        'last_read_position',
        'last_read_at',
        'unread_count',
        'notifications',
        'muted_until',
        'viewer',
    ];

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>|null  $allowlist
     * @return array<string, mixed>
     */
    public function project(array $payload, ?array $allowlist): array
    {
        $projected = [];

        foreach ($payload as $key => $value) {
            if (in_array($key, self::PRIVATE_KEYS, true)) {
                continue;
            }

            if ($allowlist !== null && ! in_array($key, $allowlist, true)) {
                continue;
            }

            $projected[$key] = $value;
        }

        return $projected;
    }
}
