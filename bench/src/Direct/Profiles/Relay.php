<?php

declare(strict_types=1);

namespace Chatom\Bench\Direct\Profiles;

use Chatom\Bench\Dataset\DeterministicId;
use Chatom\Bench\Dataset\Writers\BulkWriter;
use Chatom\Bench\Direct\Concerns\AccessesSpace;
use Chatom\Bench\Direct\Profile;
use Chatom\Bench\Direct\Stage;
use Chatom\Bench\Metrics\QueueLag;
use Chatom\Outbox\Internal\OutboxRelay;
use Generator;

/**
 * D-RELAY: drain a backlog of 50 000 open outbox rows with 1, 2 and 4 relay workers, 500 rows per claim. The latency
 * of one claim is the operation; drain time and the claim-to-dispatch lag come with it. The stand's own `relay`
 * service must be stopped while this runs (it would steal rows); `make direct` does that.
 */
final class Relay extends Profile
{
    use AccessesSpace;

    public const int BACKLOG = 50_000;

    public const int BATCH = 500;

    private ?OutboxRelay $relay = null;

    private string $since = '';

    public function id(): string
    {
        return 'D-RELAY';
    }

    public function primaryOp(): string
    {
        return 'relay_claim:p2';
    }

    public function opName(): string
    {
        return 'relay_claim';
    }

    public function stages(): array
    {
        return array_map(static fn (int $workers): Stage => new Stage('p'.$workers, $workers, 0.0, null), [1, 2, 4]);
    }

    public function prepare(Stage $stage): void
    {
        $db = $this->db();
        $table = $this->table('outbox');
        $db->table($table)->where('event_id', 'like', 'bench-relay-%')->delete();
        $this->since = gmdate('Y-m-d H:i:s');
        (new BulkWriter)->write($db, $table, ['id', 'event_id', 'space', 'event', 'payload', 'available_at', 'status', 'attempts', 'created_at', 'updated_at'], $this->rows());
    }

    public function boot(int $worker, Stage $stage): void
    {
        $this->relay = resolve(OutboxRelay::class);
    }

    public function iteration(int $worker): ?string
    {
        return ($this->relay ?? resolve(OutboxRelay::class))->process(self::BATCH) > 0 ? 'relay_claim' : null;
    }

    public function params(): array
    {
        return ['backlog' => self::BACKLOG, 'batch' => self::BATCH, 'model' => 'drain'];
    }

    /** @return array{lag_p95_ms: float, retries: int, dlq: int} */
    public function queue(string $since): array
    {
        return QueueLag::outbox($this->db(), $this->table('outbox'), $this->since !== '' ? $this->since : $since);
    }

    /** @return Generator<int, array<string, scalar|null>> */
    private function rows(): Generator
    {
        $due = gmdate('Y-m-d H:i:s', time() - 2);
        $now = gmdate('Y-m-d H:i:s');

        for ($n = 0; $n < self::BACKLOG; $n++) {
            yield [
                'id' => DeterministicId::uuid7($this->layout->seed, 'relay', $n),
                'event_id' => 'bench-relay-'.$n,
                'space' => 'default',
                'event' => 'message.created',
                'payload' => json_encode(['id' => 'bench-relay-'.$n, 'channel_id' => $this->layout->channelId(2), 'type' => 'regular', 'body' => 'bench relay '.$n], JSON_THROW_ON_ERROR),
                'available_at' => $due,
                'status' => 'open',
                'attempts' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
    }
}
