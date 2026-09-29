<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal;

use InvalidArgumentException;

final class WebhooksConfig
{
    public static function enabled(): bool
    {
        return (bool) config('chatom-webhooks.enabled', true);
    }

    /**
     * The HTTP request timeout (seconds) for a single webhook delivery POST.
     */
    public static function timeout(): int
    {
        return (int) config('chatom-webhooks.timeout', 10);
    }

    /**
     * Lease must outlive one HTTP attempt so a live worker is not reclaimed,
     * and it must be a positive bound the sweeper can recover without a callback.
     */
    public static function leaseSeconds(): int
    {
        $timeout = self::timeout();
        $lease = (int) config('chatom-webhooks.lease_seconds', $timeout + 30);

        if ($timeout < 1 || $lease <= $timeout) {
            throw new InvalidArgumentException(
                'Webhook lease_seconds must be greater than timeout.',
            );
        }

        return $lease;
    }

    /**
     * The total number of delivery attempts before a webhook delivery is parked
     * as dead (DLQ).
     */
    public static function maxAttempts(): int
    {
        return (int) config('chatom-webhooks.max_attempts', 5);
    }

    /**
     * The backoff delay (seconds) to wait before retrying after the given 1-based
     * attempt number just failed. Past the configured tail the last entry caps
     * further retries.
     */
    public static function backoff(int $attempt): int
    {
        /** @var array<int, int> $schedule */
        $schedule = config('chatom-webhooks.backoff', [10, 30, 60, 300]);

        if ($schedule === []) {
            return 0;
        }

        $index = max(0, $attempt - 1);

        return (int) ($schedule[$index] ?? $schedule[array_key_last($schedule)]);
    }

    /**
     * The number of consecutive endpoint failures that flips an endpoint's
     * is_active off (circuit breaker against a permanently broken receiver).
     */
    public static function disableAfterFailures(): int
    {
        return (int) config('chatom-webhooks.disable_after_failures', 10);
    }

    /**
     * The age in days past which dispatched outbox rows and terminal webhook
     * deliveries are eligible for pruning by chatom:prune.
     */
    public static function retentionDays(): int
    {
        return (int) config('chatom-webhooks.retention_days', 30);
    }

    public static function replayWindowSeconds(): int
    {
        return (int) config('chatom-webhooks.replay_window_seconds', 300);
    }

    public static function rotationWindowSeconds(): int
    {
        return (int) config('chatom-webhooks.rotation_window_seconds', 86400);
    }

    public static function maxRedirects(): int
    {
        return (int) config('chatom-webhooks.max_redirects', 3);
    }

    public static function maxBodyBytes(): int
    {
        return (int) config('chatom-webhooks.max_body_bytes', 262144);
    }
}
