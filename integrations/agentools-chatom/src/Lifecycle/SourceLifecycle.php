<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Lifecycle;

use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Bridge\BridgeKeys;
use AgenTools\Chatom\Bridge\BridgeScope;
use AgenTools\Chatom\Data\SourceInvalidation;
use AgenTools\Chatom\Data\SourceReference;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\DeliveryWriter;
use Chatom\Outbox\OutboxWriter;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Query\Builder;
use LogicException;

/** Only refs, monotonic dependency watermarks and no-reopen tombstones. Not an inbox/response/runtime journal. */
final readonly class SourceLifecycle
{
    public const array DEPENDENCIES = ['source', 'context', 'summary', 'memory-candidates', 'history-search', 'provider-cache', 'context-cache', 'temporary-payloads'];

    public const string DELIVERY = 'agentools.chatom.invalidate';

    public function __construct(private SpaceTransactions $transactions, private SpaceDefinitions $spaces,
        private BridgeScope $scope, private DeliveryWriter $deliveries, private OutboxWriter $outbox) {}

    public function sourceKey(?string $tenant, SpaceId $space, SourceReference $source): string
    {
        return BridgeKeys::hash(['v' => 1, 'tenant' => BridgeKeys::tenant($tenant), 'space' => $space->value, 'source' => $source->toArray()]);
    }

    public function rows(SpaceId $origin, string $table = 'agentools_sources'): Builder
    {
        if (! in_array($table, ['agentools_sources', 'agentools_cleanup_receipts'], true)) {
            throw new LogicException('BRIDGE_STORAGE_INVALID');
        }

        return $this->transactions->connection($origin)->table($this->spaces->get($this->scope->canonical($origin))->table($table));
    }

    /** Called in the source transaction, after commit-time recipient selection. Restore never readmits a captured input. */
    public function admit(SpaceId $origin, SourceReference $source, int $revision): bool
    {
        $row = $this->locked($origin, $source);

        if ($row->closed || $row->admitted || $row->watermark > $revision) {
            return false;
        }
        $this->query($origin, $source)->update(['admitted' => true, 'watermark' => $revision]);

        return true;
    }

    public function assertOpen(?string $tenant, SpaceId $origin, SourceReference $source, int $revision): void
    {
        $this->scope->assert($tenant, $origin, $this->scope->canonical($origin));
        $query = $this->query($origin, $source);

        // Reauthorize runs within the destination transaction. Serialize its last gate with source invalidation.
        if ($this->transactions->connection($origin)->transactionLevel() > 0) {
            $query->lockForUpdate();
        }
        $stored = $query->first();
        $row = $stored === null ? null : SourceWatermark::fromRow($stored);

        if (! $row instanceof SourceWatermark || ! $row->admitted || $row->closed || $row->watermark > $revision) {
            throw new BridgeFailure('SOURCE_SUPERSEDED');
        }
    }

    public function invalidate(SpaceId $origin, SourceReference $source, int $revision, string $event, string $cause): void
    {
        $row = $this->locked($origin, $source);
        $this->query($origin, $source)->update(['watermark' => max($row->watermark, $revision), 'closed' => true,
            'purged' => $row->purged || $cause === 'purge']);
        foreach (self::DEPENDENCIES as $dependency) {
            $intent = new SourceInvalidation($this->scope->tenant(), $origin, $this->scope->canonical($origin), $source, $event, $revision, $cause, $dependency);

            if ($dependency === 'source' && $cause !== 'purge') {
                $this->outbox->stage($this->spaces->get($origin), 'agentools.chatom.cleanup', $intent->dispatchEventId(), [
                    'source' => $source->toArray(), 'source_event_id' => $event, 'watermark' => $revision, 'cause' => $cause]);
            }
            $this->deliveries->stage($origin, DeliverySource::event($intent->dispatchEventId()), self::DELIVERY, $intent->key(), $intent->toArray());
        }
    }

    private function query(SpaceId $origin, SourceReference $source): Builder
    {
        return $this->rows($origin)->where('source_key', $this->sourceKey($this->scope->tenant(), $this->scope->canonical($origin), $source));
    }

    private function locked(SpaceId $origin, SourceReference $source): SourceWatermark
    {
        if ($this->transactions->connection($origin)->transactionLevel() < 1) {
            throw new LogicException('SOURCE_TRANSACTION_REQUIRED');
        }
        $this->rows($origin)->insertOrIgnore(['source_key' => $this->sourceKey($this->scope->tenant(), $this->scope->canonical($origin), $source),
            'watermark' => 0, 'admitted' => false, 'closed' => false, 'purged' => false]);

        return SourceWatermark::fromRow($this->query($origin, $source)->lockForUpdate()->sole());
    }
}
