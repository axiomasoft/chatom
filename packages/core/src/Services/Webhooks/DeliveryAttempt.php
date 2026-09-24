<?php

declare(strict_types=1);

namespace Chatom\Services\Webhooks;

use Chatom\Models\Webhooks\WebhookDelivery;
use Chatom\Support\Config;
use Illuminate\Support\Str;

/**
 * Database-owned claim and fenced completion for one delivery row.
 * A stale token updates nothing.
 */
final class DeliveryAttempt
{
    public function claim(WebhookDelivery $delivery): ?string
    {
        Config::webhookLeaseSeconds();

        if ($this->isClosed($delivery->status)) {
            return null;
        }

        $token = Str::random(32);
        $expires = now()->addSeconds(Config::webhookLeaseSeconds());
        $updated = $delivery->newQuery()
            ->whereKey($delivery->getKey())
            ->whereIn('status', ['pending', 'retryable', 'failed'])
            ->where(function ($query): void {
                $query->whereNull('lease_expires_at')
                    ->orWhere('lease_expires_at', '<=', now());
            })
            ->update([
                'status' => 'leased',
                'lease_token' => $token,
                'lease_expires_at' => $expires,
                'updated_at' => now(),
            ]);

        return $updated === 1 ? $token : null;
    }

    public function ackSuccess(WebhookDelivery $delivery, string $token): bool
    {
        return $this->transition(
            delivery: $delivery,
            token: $token,
            values: [
                'status' => 'delivered',
                'attempts' => $delivery->attempts + 1,
                'next_retry_at' => null,
                'last_error' => null,
                'lease_token' => null,
                'lease_expires_at' => null,
                'failure_class' => null,
            ],
        );
    }

    public function ackFailure(WebhookDelivery $delivery, string $token, string $failureClass, string $error): bool
    {
        $attempts = $delivery->attempts + 1;
        $exhausted = $attempts >= Config::webhookMaxAttempts();
        $error = mb_substr($error, 0, 500);

        return $this->transition(
            delivery: $delivery,
            token: $token,
            values: [
                'status' => $exhausted ? 'dead' : 'retryable',
                'attempts' => $attempts,
                'next_retry_at' => $exhausted ? null : now()->addSeconds(Config::webhookBackoff(attempt: $attempts)),
                'last_error' => $error,
                'failure_class' => $failureClass,
                'lease_token' => null,
                'lease_expires_at' => null,
            ],
        );
    }

    public function suppress(WebhookDelivery $delivery, string $token, string $reason): bool
    {
        return $this->transition(
            delivery: $delivery,
            token: $token,
            values: [
                'status' => 'suppressed',
                'next_retry_at' => null,
                'last_error' => null,
                'failure_class' => $reason,
                'lease_token' => null,
                'lease_expires_at' => null,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function transition(WebhookDelivery $delivery, string $token, array $values): bool
    {
        $values['updated_at'] = now();

        return $delivery->newQuery()
            ->whereKey($delivery->getKey())
            ->where('status', 'leased')
            ->where('lease_token', $token)
            ->update($values) === 1;
    }

    private function isClosed(string $status): bool
    {
        return in_array($status, ['delivered', 'dead', 'suppressed'], true);
    }
}
