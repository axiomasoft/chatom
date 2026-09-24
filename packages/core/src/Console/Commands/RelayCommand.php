<?php

declare(strict_types=1);

namespace Chatom\Console\Commands;

use Chatom\Jobs\DeliverWebhook;
use Chatom\Models\Webhooks\WebhookDelivery;
use Chatom\Services\Webhooks\OutboxRelay;
use Chatom\Support\Config;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;

/**
 * Drains the transactional outbox into webhook deliveries and re-arms due
 * retries (F10) — the tick of the reliable webhook channel. Run it on a short
 * schedule or as a long-running worker; it is idempotent, so overlapping ticks
 * never double-deliver. Realtime broadcast is a separate, pipe-driven path and
 * is NOT this command's concern.
 *
 * Each tick: OutboxRelay::process() fans pending outbox rows out into per-
 * endpoint deliveries + jobs, then any non-terminal delivery whose next_retry_at
 * has come due is re-dispatched. This due-retry sweep is the SINGLE owner of
 * retries — DeliverWebhook never self-releases, so retries flow only through
 * this tick. Schedule it withoutOverlapping() so two ticks can't re-arm the
 * same due row at once.
 */
final class RelayCommand extends Command
{
    protected $signature = 'chatom:relay {--limit= : Max outbox rows to drain this tick}';

    protected $description = 'Relay pending outbox events to webhook endpoints and re-dispatch due retries';

    public function handle(OutboxRelay $relay): int
    {
        // Re-arm due retries FIRST so this sweep only sees deliveries that were
        // already due at tick start; deliveries the relay creates below are
        // dispatched by the relay itself and only enter the sweep on a later tick
        // if their job never terminalized them — no in-tick double dispatch.
        $retried = $this->redispatchDueRetries();
        $relayed = $relay->process(limit: $this->limit());

        $this->components->info("Relayed {$relayed} outbox event(s), re-dispatched {$retried} due retry(ies).");

        return self::SUCCESS;
    }

    /**
     * Re-dispatch deliveries that are pending or have failed and whose backoff
     * window has elapsed (next_retry_at <= now). Terminal deliveries
     * (delivered|dead) are skipped; the job itself is idempotent on re-entry.
     */
    private function redispatchDueRetries(): int
    {
        /** @var class-string<WebhookDelivery> $deliveryClass */
        $deliveryClass = Config::model('webhook_delivery');

        $due = $deliveryClass::query()
            ->whereIn('status', ['pending', 'retryable', 'failed'])
            ->whereNotNull('next_retry_at')
            ->where('next_retry_at', '<=', now())
            ->where(function ($query): void {
                $query->whereNull('lease_expires_at')
                    ->orWhere('lease_expires_at', '<=', now());
            })
            ->get();

        $due->each(static function (WebhookDelivery $delivery): void {
            Bus::dispatch(new DeliverWebhook(deliveryId: (string) $delivery->getKey()));
        });

        return $due->count();
    }

    private function limit(): int
    {
        $limit = $this->option('limit');

        if (is_numeric($limit) && (int) $limit > 0) {
            return (int) $limit;
        }

        return 100;
    }
}
