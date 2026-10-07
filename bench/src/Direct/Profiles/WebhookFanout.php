<?php

declare(strict_types=1);

namespace Chatom\Bench\Direct\Profiles;

use Chatom\Actors\Data\ActorRef;
use Chatom\Bench\Dataset\DeterministicId;
use Chatom\Bench\Direct\Concerns\AccessesSpace;
use Chatom\Bench\Direct\Profile;
use Chatom\Bench\Direct\Stage;
use Chatom\Bench\Direct\Timing;
use Chatom\Bench\Metrics\QueueLag;
use Chatom\Bench\Results\Values;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\SendMessage;
use Illuminate\Support\Facades\Artisan;
use LogicException;
use Throwable;

/**
 * D-WEBHOOK-FANOUT: send at 10 per second while every seeded webhook endpoint is armed, once per sink mode (`fast`,
 * `slow`, `fail`). The send fans out into one delivery per endpoint, so the send latency carries the fan-out cost; the
 * delivery lag, retries and dead letters come from the deliveries table. Endpoints are armed here and disarmed afterwards.
 */
final class WebhookFanout extends Profile
{
    use AccessesSpace;

    private const array MODES = ['fast', 'slow', 'fail'];

    private const int INTERVAL_US = 100000;

    private ?Messages $messages = null;

    private string $nonce = '';

    private int $n = 0;

    private string $since = '';

    public function id(): string
    {
        return 'D-WEBHOOK-FANOUT';
    }

    public function primaryOp(): string
    {
        return 'send:fast';
    }

    public function opName(): string
    {
        return 'send';
    }

    public function stages(): array
    {
        [$warmup, $duration] = Timing::for($this->tier);

        return array_map(static fn (string $mode): Stage => new Stage($mode, 1, $warmup, $duration), self::MODES);
    }

    public function prepare(Stage $stage): void
    {
        $base = rtrim(Values::environment('BENCH_SINK_URL', 'http://sink:8080'), '/');
        $db = $this->db();
        $table = $this->table('webhook_endpoints');
        for ($n = 0; $n < $this->tier->webhookEndpoints; $n++) {
            $db->table($table)->where('id', DeterministicId::uuid7($this->layout->seed, 'webhook', $n))->update(['is_active' => true, 'url' => $base.'/hook/'.$n.'?mode='.$stage->suffix]);
        }
        $this->since = gmdate('Y-m-d H:i:s');
    }

    public function boot(int $worker, Stage $stage): void
    {
        $this->messages = resolve(Messages::class);
        $this->nonce = dechex(getmypid() === false ? 0 : getmypid()).'-'.dechex(time()).'-'.$stage->suffix;
    }

    public function iteration(int $worker): string
    {
        $channel = 2 + $this->n % ($this->tier->channels - 2);
        ($this->messages ?? throw new LogicException('Bench profile must be prepared and booted before use.'))->send(SendMessage::text(ChannelId::from($this->layout->channelId($channel)), ActorRef::of('user', $this->layout->userId($this->layout->memberOf($channel))), 'bench fanout '.$this->n)->withClientMessageId($this->nonce.'-'.$this->n++));

        return 'send';
    }

    public function pace(int $worker, float $elapsedMs): int
    {
        return max(0, self::INTERVAL_US - (int) ($elapsedMs * 1000));
    }

    public function finish(Stage $stage): void
    {
        $this->db()->table($this->table('webhook_endpoints'))->update(['is_active' => false]);

        try {
            Artisan::call('queue:clear');
        } catch (Throwable) {
            // The jobs belong to the stand; failing to clear them must not fail the measurement.
        }
    }

    public function params(): array
    {
        return ['endpoints' => $this->tier->webhookEndpoints, 'rate_per_s' => 10, 'modes' => self::MODES, 'model' => 'open'];
    }

    /** @return array{lag_p95_ms: float, retries: int, dlq: int} */
    public function queue(string $since): array
    {
        return QueueLag::deliveries($this->db(), $this->table('webhook_deliveries'), $this->since !== '' ? $this->since : $since);
    }
}
