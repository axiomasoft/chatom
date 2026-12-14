<?php

declare(strict_types=1);

use Chatom\Configuration\Data\PushSettings;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Diagnostics\Internal\Services\DoctorReportBuilder;
use Chatom\Messages\Models\Message;
use Chatom\Notifications\Enums\PushDeliveryMode;
use Chatom\Schema\Internal\Components\CoreSchemaComponent;
use Chatom\Tests\Fixtures\Api\PushDeployment;
use Chatom\Tests\Fixtures\Api\PushFixture as F;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

pest()->group('committed-baseline');
beforeEach(fn () => F::boot());

it('defaults to durable and rejects invalid delivery modes', function (): void {
    expect(app(PushSettings::class)->deliveryMode)->toBe(PushDeliveryMode::Durable);
    expect(fn () => ChatomConfig::override(['chatom.push.delivery_mode' => 'auto']) ?: app(PushSettings::class))
        ->toThrow(InvalidConfigurationException::class);
    ChatomConfig::override(['chatom.push.delivery_mode' => 'durable']);
});

it('keeps one captured mode when configuration changes inside Record before the push closer', function (): void {
    $channel = F::channel();
    $switch = true;
    DB::listen(static function (QueryExecuted $q) use (&$switch): void {
        if ($switch && str_starts_with(strtolower($q->sql), 'insert') && str_contains($q->sql, 'chatom_outbox') && ! str_contains($q->sql, 'deliveries')) {
            $switch = false;
            ChatomConfig::override(['chatom.push.delivery_mode' => 'durable']);
        }
    });
    F::send($channel);
    expect($switch)->toBeFalse()->and(F::rows()->count())->toBe(1)
        ->and(F::$bulk)->toBe([]);
    F::drain();
    expect(F::$sent)->toHaveCount(1);
});

it('fails closed with missing prerequisites for durable push', function (string $missing): void {
    $channel = F::channel();
    $schema = F::db()->getSchemaBuilder();

    if ($missing === 'member') {
        $schema->table('chatom_members', static fn ($table) => $table->dropColumn('notification_join_position'));
    } elseif ($missing === 'progress') {
        $schema->table('chatom_outbox_deliveries', static fn ($table) => $table->dropColumn('progress'));
    } else {
        $schema->rename('chatom_outbox_deliveries', 'push_fixture_ledger');
    }

    try {
        expect(fn () => F::send($channel))->toThrow($missing === 'member' ? LogicException::class : QueryException::class);
        expect(F::$bulk)->toBe([])->and(F::$sent)->toBe([])->and(Message::query()->count())->toBe(0);
    } finally {
        if ($missing === 'member') {
            $schema->table('chatom_members', static fn ($table) => $table->unsignedBigInteger('notification_join_position')->default(0));
        } elseif ($missing === 'progress') {
            $schema->table('chatom_outbox_deliveries', static fn ($table) => $table->json('progress')->nullable());
        } else {
            $schema->rename('push_fixture_ledger', 'chatom_outbox_deliveries');
        }
    }
    expect(F::rows()->count())->toBe(0);
})->with(['member', 'progress', 'ledger']);

it('qualifies an explicitly drained old-new process deployment and rejects premature durable activation', function (): void {
    $fleet = new PushDeployment;
    $sourceBase = trim((new Process(['git', 'rev-parse', 'HEAD']))->mustRun()->getOutput());
    $sha = hash_file('sha256', dirname(__DIR__, 2).'/Fixtures/Api/push-writer-process.php');

    try {
        $fleet->start('web', $sha, 'new', 'durable');
        foreach (['queue', 'scheduled', 'cli'] as $role) {
            $fleet->start($role, $sha, 'new', 'durable');
        }
        $channel = F::channel();
        F::send($channel);
        F::drain();
        F::$sent = [];
        $fleet->activate($sha);
        $current = $fleet->write('web', 1);
        F::db()->table('chatom_members')->where('actor_id', 'recipient-0')->update(['notification_join_position' => $current['notification_join_position']]);
        $probe = F::send($channel);
        F::drain();
        expect($current['notification_join_position'])->toBe(1)->and(F::$sent)->toHaveCount(1);
        $doctor = app(DoctorReportBuilder::class)->build()->toArray();
        expect($doctor['ok'])->toBeTrue()->and($doctor['slices']['DOC-PUSH']['configured_durable_ready'])->toBeTrue();
        $receipt = ['fixture_only' => true, 'artifact_sha' => $sha, 'artifact_kind' => 'controlled writer RPC executable SHA256', 'source_base_sha' => $sourceBase, 'mode' => 'durable',
            'schema_ids' => array_keys((new CoreSchemaComponent)->steps()), 'inventory' => $fleet->inventory(),
            'strict_doctor' => $doctor, 'probe_event_id' => 'message.created:'.$probe->message->id->value,
            'probe_delivery_ids' => F::rows('core.push')->pluck('delivery_id')->all(), 'old_writer_drain_receipt' => $fleet->drains];
        $directory = dirname(__DIR__, 3).'/var/quality/p3-9';

        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        file_put_contents($directory.'/qualification-'.F::db()->getDriverName().'.json', json_encode($receipt, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
    } finally {
        $fleet->close();
    }
});
