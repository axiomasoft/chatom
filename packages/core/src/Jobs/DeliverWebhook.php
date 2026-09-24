<?php

declare(strict_types=1);

namespace Chatom\Jobs;

use Chatom\Models\Webhooks\WebhookDelivery;
use Chatom\Models\Webhooks\WebhookEndpoint;
use Chatom\Services\Webhooks\WebhookDispatcher;
use Chatom\Support\Config;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Delivers one WebhookDelivery to its endpoint over signed HTTP POST — the
 * reliable webhook channel (F10), independent of realtime broadcast.
 *
 * At-least-once with exponential backoff and a dead-letter terminal state:
 *   - 2xx        → delivery 'delivered'; endpoint failure_count reset, touched.
 *   - non-2xx /
 *     transport  → attempts++, last_error recorded. If attempts are left, the
 *     exception      delivery is parked 'failed' with next_retry_at on the
 *                    configured backoff and the job returns; the relay tick
 *                    (chatom:relay) re-dispatches it once due. Otherwise it is
 *                    parked 'dead' (DLQ) and the endpoint's failure_count is
 *                    bumped — once it reaches disable_after_failures the endpoint
 *                    is auto-disabled.
 *
 * Retry has a SINGLE owner: the relay's due-retry sweep, NOT the queue. The job
 * never self-releases, so a running worker and a scheduled relay can't both
 * re-arm the same failed row (no double-POST, no attempts race). The relay is
 * required anyway to drain the outbox, so it is the natural retry heartbeat.
 *
 * Idempotent on the delivery row: a job for an already-terminal delivery
 * (delivered|dead) is a no-op, so a re-dispatch never double-delivers.
 */
final class DeliverWebhook implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        private readonly string $deliveryId,
    ) {}

    public function handle(WebhookDispatcher $dispatcher): void
    {
        $delivery = $this->resolveDelivery();

        if (! $delivery instanceof WebhookDelivery || $this->isTerminal(delivery: $delivery)) {
            return;
        }

        $endpoint = $delivery->endpoint;

        if (! $endpoint instanceof WebhookEndpoint) {
            return;
        }

        try {
            $response = $this->post(dispatcher: $dispatcher, delivery: $delivery, endpoint: $endpoint);
        } catch (Throwable $exception) {
            $this->recordFailure(delivery: $delivery, endpoint: $endpoint, error: $exception->getMessage());

            return;
        }

        if ($response->successful()) {
            $this->recordSuccess(delivery: $delivery, endpoint: $endpoint);

            return;
        }

        $this->recordFailure(
            delivery: $delivery,
            endpoint: $endpoint,
            error: "HTTP {$response->status()}",
        );
    }

    /**
     * POST the signed payload to the endpoint. The signature is HMAC-SHA256 over
     * the exact JSON body the endpoint receives, so the receiver can verify it
     * byte-for-byte with its signing_secret.
     */
    private function post(WebhookDispatcher $dispatcher, WebhookDelivery $delivery, WebhookEndpoint $endpoint): Response
    {
        $body = (string) json_encode($delivery->payload);

        return Http::timeout(Config::webhookTimeout())
            ->withHeaders([
                'Content-Type' => 'application/json',
                'X-Chatom-Event' => $delivery->event,
                'X-Chatom-Signature' => $dispatcher->sign(payload: $body, secret: $endpoint->signing_secret),
            ])
            ->withBody($body, 'application/json')
            ->post($endpoint->url);
    }

    private function recordSuccess(WebhookDelivery $delivery, WebhookEndpoint $endpoint): void
    {
        $delivery->forceFill([
            'status' => 'delivered',
            'attempts' => $delivery->attempts + 1,
            'next_retry_at' => null,
            'last_error' => null,
        ])->save();

        $endpoint->forceFill([
            'last_triggered_at' => now(),
            'failure_count' => 0,
        ])->save();
    }

    /**
     * Account a failed attempt: bump attempts, record the error, then either
     * arm the next retry (durable next_retry_at on backoff — the relay sweep
     * re-dispatches it once due, the job does NOT self-release) or, once the
     * attempt budget is spent, park the delivery dead and bump the endpoint's
     * failure counter — auto-disabling it past the configured threshold.
     */
    private function recordFailure(WebhookDelivery $delivery, WebhookEndpoint $endpoint, string $error): void
    {
        $attempts = $delivery->attempts + 1;

        if ($attempts < Config::webhookMaxAttempts()) {
            $backoff = Config::webhookBackoff(attempt: $attempts);

            $delivery->forceFill([
                'status' => 'failed',
                'attempts' => $attempts,
                'next_retry_at' => now()->addSeconds($backoff),
                'last_error' => $error,
            ])->save();

            return;
        }

        $delivery->forceFill([
            'status' => 'dead',
            'attempts' => $attempts,
            'next_retry_at' => null,
            'last_error' => $error,
        ])->save();

        $this->penalizeEndpoint(endpoint: $endpoint);
    }

    private function penalizeEndpoint(WebhookEndpoint $endpoint): void
    {
        $failures = $endpoint->failure_count + 1;

        $endpoint->forceFill([
            'failure_count' => $failures,
            'is_active' => $failures < Config::webhookDisableAfterFailures(),
        ])->save();
    }

    private function isTerminal(WebhookDelivery $delivery): bool
    {
        return in_array($delivery->status, ['delivered', 'dead'], true);
    }

    private function resolveDelivery(): ?WebhookDelivery
    {
        /** @var class-string<WebhookDelivery> $deliveryClass */
        $deliveryClass = Config::model('webhook_delivery');

        return $deliveryClass::query()->find($this->deliveryId);
    }
}
