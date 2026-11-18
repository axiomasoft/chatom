<?php

declare(strict_types=1);

use Chatom\Agents\Contracts\DurableAgentReply;
use Chatom\Agents\Data\AgentInvocation;
use Chatom\Agents\Internal\Services\AgentDelivery;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\EditMessage;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\DeliveryWriter;
use Chatom\Outbox\Internal\DeliveryClock;
use Chatom\Outbox\Internal\DeliveryJson;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\Internal\RelayDoctor;
use Chatom\Outbox\Internal\RelayHeartbeat;
use Chatom\Outbox\Internal\RelayTenant;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Support\Outbox\AgentFixture as F;
use Chatom\Tests\Support\Outbox\ReplacementAgentHandler;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

pest()->group('committed-baseline');
beforeEach(fn () => F::boot());

it('replays the first reply after a crash between two replies despite changed LLM text', function (): void {
    F::send();
    $ids = [];
    F::$work = static function (AgentInvocation $invocation, DurableAgentReply $reply) use (&$ids): void {
        $attempt = count(F::$invocations);
        $ids[] = $reply->send('answer', MessageDocument::fromPlainText('nondeterministic answer '.$attempt));
        expect($reply->completed('answer'))->toEqual($ids[0])->and($reply->completed('followup'))->toBeNull();

        if ($attempt === 1) {
            throw new RuntimeException('crash between replies');
        }
        $reply->send('followup', MessageDocument::fromPlainText('second outcome'));
    };
    F::retry();
    $crashed = ['status' => F::rows()->value('status'), 'journal' => F::journal()->count()];
    expect(F::rows()->value('status'))->toBe('pending')->and(F::journal()->count())->toBe(1);
    F::retry();
    $replayed = ['same_first_reply_id' => $ids[0]->value === $ids[1]->value, 'messages' => Message::query()->count(), 'first_reply_body' => Message::query()->findOrFail($ids[0]->value)->body,
        'committed_journal' => F::journal()->where('state', 'committed')->count(), 'status' => F::rows()->value('status')];
    expect($ids[0])->toEqual($ids[1])->and(Message::query()->count())->toBe(3)
        ->and(Message::query()->findOrFail($ids[0]->value)->body)->toBe('nondeterministic answer 1')
        ->and(F::journal()->where('state', 'committed')->count())->toBe(2)
        ->and(F::rows()->value('status'))->toBe('succeeded');
    ConformanceProofControl::verify('tests/Integration/Outbox/DurableAgentReplySlotsTest.php::replays the first reply after a crash between two replies despite changed LLM text', 'outbox-agent-reply-slots/v1', ['crashed' => $crashed, 'replayed' => $replayed,
        'outcome' => $replayed['status'] === 'succeeded' ? 'accepted' : 'rejected', 'diagnostic' => ''], $this->dataName() === '' ? null : $this->dataName());
});

it('commits message receipt and slot atomically and rolls all of them back on a journal failure', function (): void {
    F::send();
    F::$work = static fn (AgentInvocation $i, DurableAgentReply $r) => $r->send('answer', MessageDocument::fromPlainText('attempt '.count(F::$invocations)));
    $fail = true;
    DB::listen(static function (QueryExecuted $query) use (&$fail): void {
        if ($fail && str_contains($query->sql, 'agent_reply_slots') && str_starts_with(strtolower($query->sql), 'update')) {
            $fail = false;

            throw new RuntimeException('slot commit fault');
        }
    });
    F::retry();
    expect(Message::query()->count())->toBe(1)->and(F::journal()->count())->toBe(0)
        ->and(F::journal('receipts')->where('actor_type', 'matrixbot')->count())->toBe(0);
    F::retry();
    expect(Message::query()->count())->toBe(2)->and(Message::query()->where('body', 'attempt 2')->count())->toBe(1)
        ->and(F::journal('receipts')->where('actor_type', 'matrixbot')->count())->toBe(1)
        ->and(F::journal()->where('state', 'committed')->count())->toBe(1);
});

it('recovers a lost completion acknowledgement without duplicating the committed reply', function (): void {
    F::send();
    $invocationKeys = [];
    F::$work = static function (AgentInvocation $i, DurableAgentReply $r) use (&$invocationKeys): void {
        $invocationKeys[] = $i->idempotencyKey;
        $r->send('answer', MessageDocument::fromPlainText('remote output '.count(F::$invocations)));
    };
    $leases = app(DeliveryLeases::class);
    $claim = $leases->claim(F::space())[0];
    app()->makeWith(AgentDelivery::class, ['claim' => $claim])->deliver($claim->record);
    expect(F::rows()->value('status'))->toBe('leased')->and(Message::query()->count())->toBe(2);
    F::rows()->update(['leased_until' => DeliveryClock::offset(app(SpaceTransactions::class)->connection(F::space()), -1)]);
    F::retry();
    expect(Message::query()->count())->toBe(2)->and($invocationKeys[0])->toBe($invocationKeys[1])
        ->and(F::rows()->value('status'))->toBe('succeeded')->and(F::journal()->count())->toBe(1);
});

it('resumes stable streaming checkpoints and ignores changed replayed chunks', function (): void {
    F::send();
    $draft = null;
    F::$work = static function (AgentInvocation $i, DurableAgentReply $r) use (&$draft): void {
        $attempt = count(F::$invocations);
        $draft = $r->draft('draft', MessageDocument::fromPlainText('draft initial '.$attempt));
        $r->revise('draft', 'checkpoint:1', MessageDocument::fromPlainText('chunk one '.$attempt));

        if ($attempt === 1) {
            throw new RuntimeException('stream interrupted');
        }
        $r->revise('draft', 'checkpoint:2', MessageDocument::fromPlainText('final draft'));
        $r->send('final', MessageDocument::fromPlainText('published final'));
    };
    F::retry();
    $first = F::journal('agent_reply_changes')->sole();
    $firstBody = Message::query()->findOrFail($draft->value)->body;
    expect(Message::query()->findOrFail($draft->value)->body)->toBe('chunk one 1');
    F::retry();
    $resumed = ['draft_body' => Message::query()->findOrFail($draft->value)->body, 'changes' => F::journal('agent_reply_changes')->count(),
        'checkpoint_1_content_unchanged' => F::journal('agent_reply_changes')->where('change_key', 'checkpoint:1')->value('content') === $first->content,
        'checkpoint_1_revision_unchanged' => F::journal('agent_reply_changes')->where('change_key', 'checkpoint:1')->value('result_revision') === $first->result_revision,
        'journal' => F::journal()->count(), 'messages' => Message::query()->count()];
    expect(Message::query()->findOrFail($draft->value)->body)->toBe('final draft')
        ->and(F::journal('agent_reply_changes')->count())->toBe(2)
        ->and(F::journal('agent_reply_changes')->where('change_key', 'checkpoint:1')->value('content'))->toBe($first->content)
        ->and(F::journal('agent_reply_changes')->where('change_key', 'checkpoint:1')->value('result_revision'))->toBe($first->result_revision)
        ->and(F::journal()->count())->toBe(2)->and(Message::query()->count())->toBe(3);
    ConformanceProofControl::verify('tests/Integration/Outbox/DurableAgentReplySlotsTest.php::resumes stable streaming checkpoints and ignores changed replayed chunks', 'outbox-agent-reply-slots/v1', ['first_checkpoint_body' => $firstBody, 'resumed' => $resumed,
        'outcome' => $resumed['checkpoint_1_content_unchanged'] && $resumed['checkpoint_1_revision_unchanged'] ? 'accepted' : 'rejected', 'diagnostic' => ''], $this->dataName() === '' ? null : $this->dataName());
});

it('rolls back an interrupted draft change while retaining earlier committed checkpoints', function (): void {
    F::send();
    $draft = null;
    F::$work = static function (AgentInvocation $i, DurableAgentReply $r) use (&$draft): void {
        $draft = $r->draft('draft', MessageDocument::fromPlainText('initial'));
        $r->revise('draft', 'checkpoint:1', MessageDocument::fromPlainText('choice '.count(F::$invocations)));
    };
    $fail = true;
    DB::listen(static function (QueryExecuted $query) use (&$fail): void {
        if ($fail && str_contains($query->sql, 'agent_reply_changes') && str_starts_with(strtolower($query->sql), 'update')) {
            $fail = false;

            throw new RuntimeException('change commit interrupted');
        }
    });
    F::retry();
    expect(Message::query()->findOrFail($draft->value)->body)->toBe('initial')
        ->and(F::journal('agent_reply_changes')->count())->toBe(0);
    F::retry();
    expect(Message::query()->findOrFail($draft->value)->body)->toBe('choice 2')
        ->and(F::journal('agent_reply_changes')->where('state', 'committed')->count())->toBe(1);
});

it('does not overwrite a manual edit with a new streaming checkpoint', function (): void {
    F::send();
    $draft = null;
    F::$work = static function (AgentInvocation $i, DurableAgentReply $r) use (&$draft): void {
        $draft = $r->draft('draft', MessageDocument::fromPlainText('initial'));
        $r->revise('draft', 'checkpoint:1', MessageDocument::fromPlainText('first chunk'));

        if (count(F::$invocations) === 1) {
            throw new RuntimeException('paused for manual edit');
        }
        $r->revise('draft', 'checkpoint:2', MessageDocument::fromPlainText('must not overwrite'));
    };
    F::retry();
    $message = Message::query()->findOrFail($draft->value);
    app(Messages::class)->edit(new EditMessage($draft, F::$invocations[0]->agent, MessageDocument::fromPlainText('manual edit'), (int) $message->revision));
    F::retry();
    $conflict = ['body' => Message::query()->findOrFail($draft->value)->body, 'status' => F::rows()->value('status'),
        'last_error_code' => F::rows()->value('last_error_code'), 'changes' => F::journal('agent_reply_changes')->count()];
    expect(Message::query()->findOrFail($draft->value)->body)->toBe('manual edit')
        ->and(F::rows()->value('status'))->toBe('dead')->and(F::rows()->value('last_error_code'))->toBe('AGENT_REPLY_EDIT_CONFLICT')
        ->and(F::journal('agent_reply_changes')->count())->toBe(1);
    ConformanceProofControl::verify('tests/Integration/Outbox/DurableAgentReplySlotsTest.php::does not overwrite a manual edit with a new streaming checkpoint', 'outbox-agent-reply-slots/v1', ['conflict' => $conflict,
        'outcome' => $conflict['status'] === 'dead' && $conflict['body'] === 'manual edit' ? 'rejected' : 'accepted', 'diagnostic' => (string) $conflict['last_error_code']], $this->dataName() === '' ? null : $this->dataName());
});

it('reuses completed outcomes after receipt pruning and hiding the previous reply', function (): void {
    F::send();
    $id = null;
    F::$work = static function (AgentInvocation $i, DurableAgentReply $r) use (&$id): void {
        $id = $r->send('answer', MessageDocument::fromPlainText('choice '.count(F::$invocations)));

        if (count(F::$invocations) === 1) {
            throw new RuntimeException('lost response');
        }
    };
    F::retry();
    $first = $id;
    F::journal('receipts')->where('actor_type', 'matrixbot')->delete();
    Message::query()->whereKey($id->value)->update(['status' => 'hidden']);
    F::retry();
    expect($id)->toEqual($first)->and(Message::query()->count())->toBe(2)
        ->and(F::journal('receipts')->where('actor_type', 'matrixbot')->count())->toBe(0)
        ->and(Message::query()->findOrFail($id->value)->status->value)->toBe('hidden');
});

it('resumes captured v1 slots under a compatible replacement producing v2 and parks unsupported versions', function (): void {
    F::send();
    F::$work = static function (AgentInvocation $i, DurableAgentReply $r): void {
        $r->send('answer', MessageDocument::fromPlainText('choice '.count(F::$invocations)));

        if (count(F::$invocations) === 1) {
            throw new RuntimeException('deploy boundary');
        }
    };
    F::retry();
    $payload = F::rows()->value('payload');
    F::$version = 2;
    F::$supported = [1, 2];
    F::$handler = ReplacementAgentHandler::class;
    ChatomConfig::override([]);
    F::retry();
    expect(F::$invocations[1]->handlerVersion)->toBe(1)->and(F::rows()->value('payload'))->toBe($payload)
        ->and(F::journal()->value('handler_version'))->toBe(1)->and(F::journal()->count())->toBe(1)
        ->and(Message::query()->where('body', 'choice 1')->count())->toBe(1);
    // A newly accepted trigger uses v2; dropping v2 support does not reinterpret its slots as v1.
    F::send();
    F::$version = 1;
    F::$supported = [1];
    // Another recipient type's v2 support cannot authorize this old worker to claim matrixbot v2.
    F::$otherVersion = true;
    ChatomConfig::override([]);
    F::retry();
    expect(F::rows()->where('status', 'pending')->value('handler_version'))->toBe(2)
        ->and(F::rows()->where('status', 'pending')->value('attempts'))->toBe(0)
        ->and(F::$invocations)->toHaveCount(2);
    F::rows()->where('status', 'pending')->update(['created_at' => DeliveryClock::offset(app(SpaceTransactions::class)->connection(F::space()), -2)]);
    // No compatible worker heartbeat remains after the rolling overlap ends.
    app(Repository::class)->flush();
    app(DeliveryLeases::class)->parkUnsupported(F::space(), graceSeconds: 1);
    expect(F::rows()->where('status', 'dead')->value('last_error_code'))->toBe('DELIVERY_PAYLOAD_VERSION_UNSUPPORTED');
});

it('diagnoses agent versions per recipient before and after parking', function (string $type, int $version, string $handlerKey, bool $compatible): void {
    F::$version = $version;
    F::$supported = [$version];
    F::$otherVersion = true;
    ChatomConfig::override([]);
    $transactions = app(SpaceTransactions::class);
    $connection = $transactions->connection(F::space());
    $invocationKey = hash('sha256', 'doctor-'.$type);
    $transactions->run(F::space(), fn () => app(DeliveryWriter::class)->stage(F::space(), DeliverySource::event('doctor-'.$type),
        'core.agent', $type.':'.$invocationKey, ['version' => $version, 'agent' => ['type' => $type, 'id' => 'bot'],
            'handler_key' => $handlerKey, 'handler_version' => $version, 'invocation_key' => $invocationKey,
            'destination_revision' => $handlerKey.':'.$version, 'audience_policy' => 'agent']));
    $createdAt = DeliveryClock::offset($connection, -2);
    F::rows()->update(['created_at' => $createdAt]);
    F::$version = 1;
    F::$supported = [1];
    ChatomConfig::override([]);
    expect(app(PluginContributions::class)->graph()->deliveries['core.agent']->supportedVersions)->toBe([1, 2]);
    $space = app(SpaceDefinitions::class)->default();
    app(RelayHeartbeat::class)->record($space, true);
    $leases = app(DeliveryLeases::class);

    foreach (['pending', $compatible ? 'pending' : 'dead'] as $status) {
        if (! $compatible) {
            expect($leases->claim(F::space()))->toBe([]);
        }
        [$findings, $facts] = app(RelayDoctor::class)->slice($space);
        expect($facts['oldest_unsupported_at'])->toBe($compatible ? null : $createdAt)
            ->and(array_column($findings, 'code'))->toBe($compatible ? [] : ($status === 'dead' ? ['DELIVERY_PAYLOAD_VERSION_UNSUPPORTED', 'DOC-RELAY-DEAD'] : ['DELIVERY_PAYLOAD_VERSION_UNSUPPORTED']))
            ->and(F::rows()->value('status'))->toBe($status)->and(F::rows()->value('attempts'))->toBe(0);

        if ($status === 'pending') {
            expect($leases->parkUnsupported(F::space(), graceSeconds: 1))->toBe($compatible ? 0 : 1);
        }
    }
    expect($leases->claim(F::space()))->toHaveCount($compatible ? 1 : 0)
        ->and(F::rows()->value('attempts'))->toBe($compatible ? 1 : 0)
        ->and(F::rows()->value('last_error_code'))->toBe($compatible ? null : 'DELIVERY_PAYLOAD_VERSION_UNSUPPORTED');
})->with([
    'unsupported matrixbot v2 despite other recipient support' => ['matrixbot', 2, 'matrix', false],
    'compatible matrixbot v1' => ['matrixbot', 1, 'matrix', true],
    'compatible other_bot v2' => ['other_bot', 2, 'other', true],
]);

it('fences a stale worker from starting another reply after lease expiry and reclamation', function (): void {
    $proofObservations = [];
    F::send();
    $staleReply = null;
    F::$work = static function (AgentInvocation $i, DurableAgentReply $r) use (&$staleReply): void {
        $staleReply = $r;
    };
    $leases = app(DeliveryLeases::class);
    $old = $leases->claim(F::space())[0];
    app()->makeWith(AgentDelivery::class, ['claim' => $old])->deliver($old->record);
    F::rows()->update(['leased_until' => DeliveryClock::offset(app(SpaceTransactions::class)->connection(F::space()), -1)]);
    $leases->recover(F::space());
    $new = $leases->claim(F::space())[0];
    expect(ConformanceProofControl::observeException(fn () => $staleReply->send('answer', MessageDocument::fromPlainText('stale')), $proofObservations, 'attempt-1'))->toThrow(RuntimeException::class, 'AGENT_INVOCATION_LEASE_LOST');
    expect($new->token)->not->toBe($old->token)->and(F::journal()->count())->toBe(0)->and(Message::query()->count())->toBe(1);
    ConformanceProofControl::verifyExceptions('tests/Integration/Outbox/DurableAgentReplySlotsTest.php::fences a stale worker from starting another reply after lease expiry and reclamation', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('keeps the normal message fingerprint guard strict while semantic slots accept changed proposals', function (): void {
    F::send();
    F::$work = static function (AgentInvocation $i, DurableAgentReply $r): void {
        $first = $r->send('answer', MessageDocument::fromPlainText('first'));
        expect($r->send('answer', MessageDocument::fromPlainText('changed')))->toEqual($first);
        $command = new SendMessage($i->channel, $i->agent, MessageDocument::fromPlainText('plain'), clientMessageId: 'plain-key');
        app(Messages::class)->send($command);
        expect(fn () => app(Messages::class)->send(new SendMessage($i->channel, $i->agent,
            MessageDocument::fromPlainText('changed plain'), clientMessageId: 'plain-key')))->toThrow(ReceiptConflictException::class, 'fingerprint_mismatch');
    };
    $claim = app(DeliveryLeases::class)->claim(F::space())[0];
    $result = app()->makeWith(AgentDelivery::class, ['claim' => $claim])->deliver($claim->record);
    app(DeliveryLeases::class)->settle($claim, $result);
    expect(F::rows()->value('status'))->toBe('succeeded')->and(Message::query()->count())->toBe(3);
});

it('rejects noncanonical slot and change keys without creating durable work', function (): void {
    F::send();
    F::$work = static function (AgentInvocation $i, DurableAgentReply $r): void {
        foreach (['', 'answer ', str_repeat('a', 129)] as $key) {
            expect(fn () => $r->send($key, MessageDocument::fromPlainText('bad')))->toThrow(InvalidArgumentException::class, 'AGENT_REPLY_KEY_INVALID');
        }
        $r->draft('draft', MessageDocument::fromPlainText('initial'));
        expect(fn () => $r->revise('draft', '', MessageDocument::fromPlainText('bad')))->toThrow(InvalidArgumentException::class, 'AGENT_REPLY_KEY_INVALID');
        expect(fn () => $r->revise('absent', 'chunk', MessageDocument::fromPlainText('bad')))->toThrow(RuntimeException::class, 'AGENT_REPLY_DRAFT_REQUIRED');
    };
    F::retry();
    expect(F::journal()->count())->toBe(1)->and(F::journal('agent_reply_changes')->count())->toBe(0)
        ->and(F::rows()->value('status'))->toBe('succeeded');
});

it('serializes overlapping workers choosing different content for the same semantic slot', function (): void {
    F::send();
    $claim = app(DeliveryLeases::class)->claim(F::space())[0];
    $ids = [];

    if (app(SpaceTransactions::class)->connection(F::space())->getDriverName() === 'sqlite') {
        // SQLite :memory: serializes DB transactions. Both invocations overlap outside those transactions.
        F::$work = static function (AgentInvocation $i, DurableAgentReply $r) use (&$ids): void {
            $worker = Fiber::suspend();
            $ids[] = $r->send('answer', MessageDocument::fromPlainText('worker '.$worker))->value;
        };
        $workers = [];
        for ($i = 0; $i < 2; $i++) {
            $workers[] = new Fiber(static fn () => app()->makeWith(AgentDelivery::class, ['claim' => $claim])->deliver($claim->record));
            $workers[$i]->start();
        }
        foreach ($workers as $i => $worker) {
            $worker->resume($i);
        }
    } else {
        // Each process opens its own PDO. SIGKILL also proves journal durability without a delivery ack.
        foreach (array_keys(app('db')->getConnections()) as $name) {
            app('db')->purge($name);
        }
        $workers = [];

        try {
            for ($i = 0; $i < 2; $i++) {
                [$parent, $child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                $pid = pcntl_fork();

                if ($pid === -1) {
                    throw new RuntimeException('fork failed');
                }

                if ($pid === 0) {
                    fclose($parent);

                    try {
                        fwrite($child, "ready\n");
                        fgets($child);
                        F::$work = static function (AgentInvocation $invocation, DurableAgentReply $reply) use ($child, $i): void {
                            $id = $reply->send('answer', MessageDocument::fromPlainText('worker '.$i));
                            fwrite($child, $id->value."\n");
                        };
                        app()->makeWith(AgentDelivery::class, ['claim' => $claim])->deliver($claim->record);
                    } catch (Throwable $error) {
                        fwrite($child, 'ERROR:'.$error::class.':'.$error->getMessage()."\n");
                    }
                    posix_kill(getmypid(), SIGKILL);
                    exit(2);
                }
                fclose($child);
                stream_set_timeout($parent, 20);
                $workers[] = [$pid, $parent];
            }
            foreach ($workers as [$pid, $pipe]) {
                expect(trim(fgets($pipe)))->toBe('ready');
            }
            foreach ($workers as [$pid, $pipe]) {
                fwrite($pipe, "go\n");
            }
            foreach ($workers as [$pid, $pipe]) {
                $id = trim(fgets($pipe));
                expect($id)->not->toStartWith('ERROR:')->not->toBe('');
                $ids[] = $id;
                pcntl_waitpid($pid, $status);
                expect(pcntl_wifsignaled($status))->toBeTrue()->and(pcntl_wtermsig($status))->toBe(SIGKILL);
            }
        } finally {
            foreach ($workers as [$pid, $pipe]) {
                if (pcntl_waitpid($pid, $status, WNOHANG) === 0) {
                    posix_kill($pid, SIGKILL);
                    pcntl_waitpid($pid, $status);
                }
                fclose($pipe);
            }
        }
    }
    expect($ids)->toHaveCount(2)->and($ids[0])->toBe($ids[1])->and(F::journal()->count())->toBe(1)
        ->and(Message::query()->count())->toBe(2)->and(Message::query()->findOrFail($ids[0])->body)->toBeIn(['worker 0', 'worker 1']);
});

it('rolls back a new reply if its lease expires during the reply transaction', function (): void {
    F::send();
    F::$work = static fn (AgentInvocation $i, DurableAgentReply $r) => $r->send('answer', MessageDocument::fromPlainText('late'));
    $expire = true;
    DB::listen(static function (QueryExecuted $query) use (&$expire): void {
        if ($expire && str_contains($query->sql, 'agent_reply_slots') && str_starts_with(strtolower($query->sql), 'update')) {
            $expire = false;
            F::rows()->update(['leased_until' => DeliveryClock::offset(app(SpaceTransactions::class)->connection(F::space()), -1)]);
        }
    });
    F::retry();
    expect(Message::query()->count())->toBe(1)->and(F::journal()->count())->toBe(0)
        ->and(F::rows()->value('last_error_code'))->toBe('AGENT_INVOCATION_LEASE_LOST');
});

it('resumes an imported pending slot with its persisted choice rather than retry text', function (): void {
    F::send();
    F::$work = static function (AgentInvocation $i, DurableAgentReply $r): void {
        $content = DeliveryJson::encode(MessageDocument::fromPlainText('imported choice')->toArray());
        $strategy = app(SpaceDefinitions::class)->get($i->space)->idStrategyKey();
        $key = match ($strategy) {
            'bigint' => [], 'ulid' => ['id' => (string) Str::ulid()],
            default => ['id' => (string) Str::uuid7()],
        };
        $clock = DeliveryClock::now(app(SpaceTransactions::class)->connection($i->space));
        F::journal()->insert([...$key, 'originating_space' => $i->space->value,
            'tenant_fingerprint' => RelayTenant::fingerprint($i->tenant?->value),
            'invocation_key' => $i->invocationKey, 'handler_version' => $i->handlerVersion,
            'slot' => 'answer', 'kind' => 'send', 'initial_content' => $content,
            'initial_content_hash' => hash('sha256', $content), 'message_id' => null,
            'authored_revision' => null, 'state' => 'pending', 'created_at' => $clock, 'updated_at' => $clock]);
        $id = $r->send('answer', MessageDocument::fromPlainText('changed retry choice'));
        expect(Message::query()->findOrFail($id->value)->body)->toBe('imported choice');
    };
    F::retry();
    expect(F::journal()->where('state', 'committed')->count())->toBe(1)->and(Message::query()->count())->toBe(2)
        ->and(F::rows()->value('status'))->toBe('succeeded');
});
