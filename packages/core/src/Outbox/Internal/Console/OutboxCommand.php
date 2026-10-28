<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal\Console;

use Chatom\Actors\Data\ActorRef;
use Chatom\Outbox\Data\DeliveryId;
use Chatom\Outbox\Internal\DeliveryOperator;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Telemetry\Signals;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * One outbox command family. `status` is read-only. `redrive` is a dry-run until `--apply`,
 * and apply requires explicit stable delivery ids.
 */
final class OutboxCommand extends Command
{
    protected $signature = 'chatom:outbox
        {action : status or redrive}
        {--space=default : Space id}
        {--consumer= : Delivery consumer key}
        {--status= : pending, leased, succeeded, cancelled or dead}
        {--limit=100 : Row cap, at most 500}
        {--json : Print JSON}
        {--id=* : Stable delivery ids, required for redrive}
        {--apply : Write the redrive; omit for a dry-run}
        {--actor=operator : Operator actor id}
        {--reason=OPERATOR_REDRIVE : Audit reason}';

    protected $description = 'Inspect delivery state or redrive explicit dead deliveries';

    public function handle(OutboxStatus $status, DeliveryOperator $operator, Signals $signals, SpaceRegistry $spaces): int
    {
        $action = $this->argument('action');

        if (! is_string($action) || ! in_array($action, ['status', 'redrive'], true)) {
            $this->components->error('Action must be status or redrive.');

            return self::INVALID;
        }
        $apply = $this->option('apply') === true;

        if ($action === 'status' && $apply) {
            $this->components->error('status is read-only. Omit --apply.');

            return self::INVALID;
        }
        $space = $this->space($spaces);

        if (! $space instanceof SpaceId) {
            return self::INVALID;
        }
        $consumer = $this->consumer();

        if ($consumer === false) {
            return self::INVALID;
        }
        $filter = $this->statusFilter();

        if ($filter === false) {
            return self::INVALID;
        }
        $limit = $this->limit();

        if ($limit === null) {
            return self::INVALID;
        }
        $ids = $this->ids();

        if ($ids === false) {
            return self::INVALID;
        }

        if ($action === 'redrive' && $ids === []) {
            $this->components->error('redrive requires explicit stable delivery ids (--id).');

            return self::INVALID;
        }
        $reason = $this->option('reason');

        if (! is_string($reason) || preg_match('/^[a-zA-Z0-9_.:-]{1,128}$/D', $reason) !== 1) {
            $this->components->error('Reason must be a short diagnostic token.');

            return self::INVALID;
        }

        try {
            $actor = ActorRef::of(type: 'operator', id: (string) $this->option('actor'));
        } catch (Throwable) {
            $this->components->error('Actor id is invalid.');

            return self::INVALID;
        }
        $rows = $action === 'status'
            ? $status->inspect($space, $consumer, $filter, $limit, $ids)
            : $status->plan($space, $ids, $consumer, $filter, $limit);
        $writes = false;

        if ($action === 'redrive' && $apply) {
            foreach ($rows as $index => $row) {
                if ($row['eligible'] !== true) {
                    continue;
                }

                try {
                    $applied = $operator->redrive(
                        $space,
                        DeliveryId::from($row['delivery_id']),
                        (int) $row['handler_version'],
                        $actor,
                        $reason,
                    );
                } catch (LogicException $exception) {
                    $rows[$index]['outcome'] = 'refused';
                    $rows[$index]['eligible'] = false;
                    $rows[$index]['reason'] = $exception->getMessage();
                    $applied = false;
                }

                if ($applied) {
                    $writes = true;
                    $rows[$index]['outcome'] = 'applied';
                    $rows[$index]['status'] = 'pending';
                    $rows[$index]['attempt'] = 0;
                    $rows[$index]['lease'] = 'none';
                    $rows[$index]['safe_action'] = 'wait';
                } elseif ($rows[$index]['outcome'] === 'eligible') {
                    $rows[$index]['outcome'] = 'refused';
                    $rows[$index]['eligible'] = false;
                    $rows[$index]['reason'] = 'not_applied';
                }
            }
        }
        $report = [
            'action' => $action,
            'space' => $space->value,
            'apply' => $apply,
            'writes' => $writes,
            'rows' => $rows,
        ];
        $this->observe($signals, $report, $apply);
        $public = $this->publish($report);

        if ($this->option('json') === true) {
            $this->line(json_encode($public, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        $this->line($public['action'].' space='.$public['space'].' writes='.($public['writes'] ? 'true' : 'false'));

        foreach ($public['rows'] as $row) {
            $this->line(implode(' ', [
                (string) ($row['delivery_id'] ?? '-'),
                (string) ($row['status'] ?? '-'),
                (string) ($row['lease'] ?? '-'),
                (string) ($row['safe_action'] ?? '-'),
                (string) ($row['error_code'] ?? '-'),
            ]));
        }

        return self::SUCCESS;
    }

    private function space(SpaceRegistry $spaces): ?SpaceId
    {
        $raw = $this->option('space');

        try {
            $space = SpaceId::from(is_string($raw) && $raw !== '' ? $raw : 'default');
            $spaces->get($space->value);
        } catch (Throwable) {
            $this->components->error('Space id is invalid.');

            return null;
        }

        return $space;
    }

    private function consumer(): string|false|null
    {
        $consumer = $this->option('consumer');

        if (! is_string($consumer) || $consumer === '') {
            return null;
        }

        if (preg_match('/^[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)+$/D', $consumer) !== 1) {
            $this->components->error('Consumer key is invalid.');

            return false;
        }

        return $consumer;
    }

    private function statusFilter(): string|false|null
    {
        $status = $this->option('status');

        if (! is_string($status) || $status === '') {
            return null;
        }

        if (! in_array($status, ['pending', 'leased', 'succeeded', 'cancelled', 'dead'], true)) {
            $this->components->error('Status filter is invalid.');

            return false;
        }

        return $status;
    }

    private function limit(): ?int
    {
        $limit = $this->option('limit');

        if ($limit === null || $limit === '') {
            return 100;
        }

        if (! is_numeric($limit) || (int) $limit < 1) {
            $this->components->error('Limit must be a positive integer.');

            return null;
        }

        return min((int) $limit, OutboxStatus::LIMIT_CAP);
    }

    /** @return list<string>|false */
    private function ids(): array|false
    {
        $raw = $this->option('id');
        $ids = [];

        foreach (is_array($raw) ? $raw : [] as $id) {
            if (! is_string($id) || $id === '' || isset($ids[$id])) {
                continue;
            }

            try {
                DeliveryId::from($id);
            } catch (InvalidArgumentException) {
                $this->components->error('Delivery id is invalid.');

                return false;
            }
            $ids[$id] = $id;
        }
        $list = array_values($ids);

        if (count($list) > OutboxStatus::LIMIT_CAP) {
            $this->components->error('Too many delivery ids.');

            return false;
        }

        return $list;
    }

    /** @param  array<string, mixed>  $report */
    private function observe(Signals $signals, array $report, bool $apply): void
    {
        $correlation = (string) Str::uuid7();
        $signals->operation(
            id: $correlation,
            correlation: $correlation,
            space: $report['space'],
            operation: 'outbox.'.$report['action'],
            plugin: 'core',
            actorKind: 'operator',
            phase: $apply ? 'apply' : 'inspect',
            outcome: $report['writes'] === true ? 'created' : 'unchanged',
            duration: 0,
            retry: 0,
            receipt: $apply ? 'redrive' : ($report['action'] === 'status' ? 'status' : 'dry-run'),
        );

        if ($report['action'] !== 'redrive') {
            return;
        }

        foreach ($report['rows'] as $row) {
            if (! isset($row['destination_key'], $row['delivery_id'])) {
                continue;
            }
            $signals->deliveryState(
                event: is_string($row['event_id'] ?? null) ? $row['event_id'] : null,
                deliveryId: (string) $row['delivery_id'],
                consumer: (string) ($row['consumer'] ?? 'other'),
                destinationKey: (string) $row['destination_key'],
                attempt: (int) ($row['attempt'] ?? 0),
                status: (string) ($row['status'] ?? 'other'),
                lease: (string) ($row['lease'] ?? 'none'),
                latency: 0,
                errorCode: is_string($row['error_code'] ?? null) ? $row['error_code'] : null,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function publish(array $report): array
    {
        $report['rows'] = array_map(static function (array $row): array {
            unset($row['destination_key'], $row['redrive_expired']);

            return $row;
        }, $report['rows']);

        return $report;
    }
}
