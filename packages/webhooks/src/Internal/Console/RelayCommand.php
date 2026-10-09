<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Console;

use Chatom\Outbox\OutboxRelay;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\Internal\Services\WebhookStorage;
use Chatom\Webhooks\Internal\Support\StoredValue;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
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

    public function handle(OutboxRelay $relay, SpaceDefinitions $spaces): int
    {
        // Re-arm due retries FIRST so this sweep only sees deliveries that were
        // already due at tick start; deliveries the relay creates below are
        // dispatched by the relay itself and only enter the sweep on a later tick
        // if their job never terminalized them — no in-tick double dispatch.
        $retried = 0;
        $visited = [];

        foreach ($spaces->all() as $space) {
            $storage = $space->connectionName().':'.$space->table('webhook_deliveries');

            if (isset($visited[$storage])) {
                continue;
            }

            $visited[$storage] = true;
            $retried += $this->redispatchDueRetries($space);
        }
        $relayed = $relay->process(limit: $this->limit());

        $this->components->info("Relayed {$relayed} outbox event(s), re-dispatched {$retried} due retry(ies).");

        return self::SUCCESS;
    }

    /**
     * Re-dispatch deliveries that are pending or have failed and whose backoff
     * window has elapsed (next_retry_at <= now). Terminal deliveries
     * (delivered|dead) are skipped; the job itself is idempotent on re-entry.
     */
    private function redispatchDueRetries(Space $space): int
    {
        $connection = resolve(SpaceTransactions::class)->connection(SpaceId::from(($space)->getId()));

        if (! $connection->getSchemaBuilder()->hasTable($space->table('webhook_deliveries'))) {
            return 0;
        }

        // Two disjoint branches in UNION ALL, not one OR: under OR MySQL ranges a single (status, …) index over
        // every leased row (or every ready one) instead of seeking each branch on its own index.
        $expired = WebhookStorage::delivery($space)->newQuery()
            ->where('status', 'leased')
            ->where('lease_expires_at', '<=', now());
        $due = WebhookStorage::delivery($space)->newQuery()
            ->tap(static fn (Builder $query) => $query->getQuery()->whereIn('status', ['pending', 'retryable', 'failed']))
            ->where('next_retry_at', '<=', now())
            ->unionAll($expired)
            ->get();

        $spaceId = $space->getId();
        $due->each(static function (WebhookDelivery $delivery) use ($spaceId): void {
            Bus::dispatch(new DeliverWebhook(deliveryId: StoredValue::string($delivery->getKey()), spaceId: $spaceId));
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
