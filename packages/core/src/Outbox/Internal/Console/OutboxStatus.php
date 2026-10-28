<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal\Console;

use Chatom\Outbox\Internal\DeliveryClock;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\Internal\DeliveryStorage;
use Chatom\Outbox\Internal\RelayTenant;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use stdClass;

/** Read-only delivery diagnosis. Payload, scope and lease tokens stay out of the report. */
final readonly class OutboxStatus
{
    public const int LIMIT_CAP = 500;

    public const int REDRIVE_HORIZON_SECONDS = 30 * 86400;

    public function __construct(
        private DeliveryLeases $leases,
        private SpaceTransactions $transactions,
        private SpaceDefinitions $spaces,
        private RelayTenant $tenants,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function inspect(SpaceId $space, ?string $consumer, ?string $status, int $limit, array $ids = []): array
    {
        if (! $this->ready($space)) {
            return [];
        }
        $query = $this->leases->rows($space)->orderBy('created_at')->orderBy('id')->limit($limit);

        if ($consumer !== null) {
            $query->where('consumer_key', $consumer);
        }

        if ($status !== null) {
            $query->where('status', $status);
        }

        if ($ids !== []) {
            $query->whereIn('delivery_id', $ids);
        }

        return array_map(fn (stdClass $row): array => $this->present($space, $row), $query->get($this->columns())->all());
    }

    /**
     * @param  list<string>  $ids
     * @return list<array<string, mixed>>
     */
    public function plan(SpaceId $space, array $ids): array
    {
        $found = [];

        if ($this->ready($space) && $ids !== []) {
            foreach ($this->leases->rows($space)->whereIn('delivery_id', $ids)->get($this->columns()) as $row) {
                $found[$row->delivery_id] = $row;
            }
        }
        $rows = [];

        foreach ($ids as $id) {
            $row = $found[$id] ?? null;

            if (! $row instanceof stdClass) {
                $rows[] = [
                    'delivery_id' => $id,
                    'outcome' => 'missing',
                    'eligible' => false,
                    'reason' => 'missing',
                    'safe_action' => 'inspect',
                ];

                continue;
            }
            $presented = $this->present($space, $row);
            $eligible = $presented['safe_action'] === 'redrive';
            $rows[] = [
                ...$presented,
                'outcome' => $eligible ? 'eligible' : 'refused',
                'eligible' => $eligible,
                'reason' => $eligible ? null : $this->refusal($presented),
            ];
        }

        return $rows;
    }

    /** @return list<string> */
    private function columns(): array
    {
        return [
            'delivery_id', 'source_event_id', 'consumer_key', 'destination_key', 'attempts', 'status',
            'leased_until', 'last_error_code', 'created_at', 'handler_version', 'scope', 'originating_space',
        ];
    }

    private function ready(SpaceId $space): bool
    {
        $connection = $this->transactions->connection($space);

        return $connection->getSchemaBuilder()->hasTable(DeliveryStorage::table($this->spaces, $space));
    }

    /** @return array<string, mixed> */
    private function present(SpaceId $space, stdClass $row): array
    {
        $connection = $this->transactions->connection($space);
        $now = DeliveryClock::read($connection)->format('Y-m-d H:i:s');
        $lease = $this->lease($row, $now);
        $expired = is_string($row->created_at) && $row->created_at < DeliveryClock::offset($connection, -self::REDRIVE_HORIZON_SECONDS);
        $stale = $this->scopeStale($row->scope, $row->originating_space, RelayTenant::fingerprint($this->tenants->current()));
        $status = is_string($row->status) ? $row->status : 'other';

        return [
            'delivery_id' => $row->delivery_id,
            'event_id' => $row->source_event_id,
            'consumer' => $row->consumer_key,
            'destination_key' => is_string($row->destination_key) ? $row->destination_key : '',
            'destination_hash' => hash('sha256', is_string($row->destination_key) ? $row->destination_key : ''),
            'attempt' => (int) $row->attempts,
            'status' => $status,
            'lease' => $lease,
            'error_code' => $this->errorCode($row->last_error_code),
            'safe_action' => $stale ? 'restore_scope' : $this->safeAction($status, $lease, $expired),
            'handler_version' => (int) $row->handler_version,
            'scope_stale' => $stale,
            'redrive_expired' => $expired,
        ];
    }

    private function lease(stdClass $row, string $now): string
    {
        if ($row->status !== 'leased' || ! is_string($row->leased_until) || $row->leased_until === '') {
            return 'none';
        }

        return $row->leased_until < $now ? 'expired' : 'active';
    }

    private function safeAction(string $status, string $lease, bool $expired): string
    {
        return match ($status) {
            'pending' => 'wait',
            'leased' => $lease === 'expired' ? 'recover_lease' : 'wait_lease',
            'succeeded', 'cancelled' => 'none',
            'dead' => $expired ? 'redrive_expired' : 'redrive',
            default => 'inspect',
        };
    }

    /** @param  array<string, mixed>  $row */
    private function refusal(array $row): string
    {
        if ($row['scope_stale'] === true) {
            return 'scope_stale';
        }

        if ($row['redrive_expired'] === true) {
            return 'redrive_expired';
        }

        return 'not_dead';
    }

    private function scopeStale(mixed $scope, mixed $origin, string $fingerprint): bool
    {
        $decoded = is_string($scope) ? json_decode($scope, true) : null;

        if (! is_array($decoded)) {
            return true;
        }
        $compatibility = $decoded['compatibility_fingerprint'] ?? null;

        return ($decoded['tenant_fingerprint'] ?? null) !== $fingerprint
            || ($decoded['originating_space'] ?? null) !== $origin
            || ! is_string($compatibility) || $compatibility === '';
    }

    private function errorCode(mixed $code): ?string
    {
        if (! is_string($code) || $code === '') {
            return null;
        }

        return preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $code) === 1 ? $code : 'other';
    }
}
