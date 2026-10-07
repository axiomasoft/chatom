<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Enums\SignalName;
use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;
use Chatom\Webhooks\Internal\Support\StoredValue;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Database-owned claim and fenced completion for one delivery row.
 * A stale token updates nothing.
 */
final class WebhookDeliveryAttempt
{
    public function __construct(
        private readonly SignalRecorder $signals,
        private readonly WebhookDeliveryPolicy $policy,
    ) {}

    public function claim(WebhookDelivery $delivery): ?string
    {
        $token = Str::random(32);
        $expires = now()->addSeconds($this->policy->leaseSeconds);
        $updated = $delivery->newQuery()
            ->whereKey($delivery->getKey())
            ->where(function (Builder $query): void {
                $query->where(function (Builder $due): void {
                    $due->tap(static fn (Builder $query) => $query->getQuery()->whereIn('status', ['pending', 'retryable', 'failed']))
                        ->where('next_retry_at', '<=', now());
                })->orWhere(function (Builder $expired): void {
                    $expired->where('status', 'leased')
                        ->where('lease_expires_at', '<=', now());
                });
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
        $exhausted = $attempts >= $this->policy->maxAttempts;
        $error = mb_substr($error, 0, 500);

        return $this->transition(
            delivery: $delivery,
            token: $token,
            values: [
                'status' => $exhausted ? 'dead' : 'retryable',
                'attempts' => $attempts,
                'next_retry_at' => $exhausted ? null : now()->addSeconds($this->policy->backoffFor(attempt: $attempts)),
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

        $ok = $delivery->getConnection()->table($delivery->getTable())
            ->where($delivery->getKeyName(), $delivery->getKey())
            ->where('status', 'leased')
            ->where('lease_token', $token)
            ->update($values) === 1;

        if ($ok) {
            $failureClass = $values['failure_class'] ?? null;
            $labels = ['outcome' => StoredValue::string($values['status'])];

            if (is_string($failureClass) && $failureClass !== '') {
                $labels['failure_class'] = $failureClass;
            }

            $this->signals->count(signal: SignalName::DeliveryOutcome, value: 1, labels: $labels);

            if (($values['status'] ?? null) === 'dead') {
                $this->signals->count(signal: SignalName::Dlq, value: 1, labels: $labels);
            }
        }

        return $ok;
    }
}
