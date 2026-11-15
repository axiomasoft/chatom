<?php

declare(strict_types=1);

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Poll\PollServiceProvider;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Fixtures\Schema\Populated\Crm\CrmAttachment;
use Chatom\Tests\Fixtures\Schema\Populated\PopulatedBaseline;
use Chatom\Tests\Fixtures\Schema\Populated\PopulatedModules;
use Chatom\Tests\Support\Extraction\RelocationActors;
use Chatom\Tests\Support\Extraction\RelocationInstallation;
use Chatom\Tests\Support\Extraction\RelocationJobs;
use Chatom\Tests\Support\Extraction\WithRelocationRuntime;
use Chatom\VoiceMessage\VoiceMessageServiceProvider;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Contracts\WebhookSecretStore;
use Chatom\Webhooks\Data\WebhookEndpointId;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\Internal\Services\DeliveryGate;
use Chatom\Webhooks\Internal\Services\WebhookEgress;
use Chatom\Webhooks\Internal\Services\WebhookSignature;
use Chatom\Webhooks\WebhooksServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * The package extraction rehearsal. Each case builds the populated installation of the current tree through the real
 * install path and compares it with the fixed accepted-P5.5 schema baseline in tests/Fixtures/Relocation/accepted-p55.
 * The original pre-extraction snapshot, queued jobs and secrets remain archived byte for byte. The checks cover: rows, DDL, journal, wrapper names, stored file locators and space fingerprints; the queued jobs serialized
 * then still run; the webhook secret still decrypts and signs; an idempotent operation writes the same receipt and
 * replays it without a new row; a new send works in the bigint space crm; and a package whose provider is no longer
 * registered, then registered again, over the populated database changes nothing and runs no step twice. The snapshot
 * predates the schema registry and the reviewed forward steps: historicalSnapshot() projects only their empty tables
 * and NULL columns. Full current snapshots still cover every new field through provider removal and reinstall.
 *
 * A red case here is not fixed by capturing again: the move is undone or amended.
 */
pest()->group('shared-baseline');
uses(WithRelocationRuntime::class);

const RELOCATION_AT = '2026-10-01 12:00:00';

/** Service provider and schema component of each owner; the core adapters are always on and own no tables. */
const RELOCATION_PROVIDERS = [
    'attachments' => [AttachmentsServiceProvider::class, 'attachments'],
    'webhooks' => [WebhooksServiceProvider::class, 'webhooks'],
    'poll' => [PollServiceProvider::class, 'poll'],
    'voice-message' => [VoiceMessageServiceProvider::class, null],
    'forum' => [ForumServiceProvider::class, 'forum'],
];

beforeEach(function (): void {
    relocationClock();
    $this->installation = RelocationInstallation::build($this->app);
});

afterEach(function (): void {
    $this->installation->tearDown();
    Carbon::setTestNow();
    Str::createUuidsNormally();
});

/** Fixed time and uuid sequence: a rebuild and an operation write the same bytes on every tree. */
function relocationClock(): void
{
    Carbon::setTestNow(RELOCATION_AT);
    $counter = 0x1000;
    Str::createUuidsUsing(static function () use (&$counter): string {
        return sprintf('00000000-0000-7000-8000-%012x', ++$counter);
    });
}

/** The runtime fakes of the populated host: no queue worker, no network. */
function relocationFakes(): void
{
    Queue::fake();
    app()->forgetInstance(WebhookEgress::class);
    app()->forgetInstance(DeliveryGate::class);
    // Egress pins the resolved address, so the request may leave under another URL: every request answers 200.
    Http::fake(['*' => Http::response('', 200)]);
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $host): array
        {
            return ['93.184.216.34'];
        }
    });
}

/**
 * migrate, chatom:schema:sync and chatom:schema:status on the installation as it is.
 *
 * @return array{journal: int, written: int, states: array<string, string>}
 */
function relocationInstallCommands(): array
{
    $before = DB::table('migrations')->count();
    expect(Artisan::call('migrate'))->toBe(0);
    expect(Artisan::call('chatom:schema:sync', ['--json' => true]))->toBe(0);
    $sync = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $code = Artisan::call('chatom:schema:status', ['--json' => true]);
    $output = Artisan::output();
    expect($code)->toBe(0, $output);
    $status = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

    // The retired steps of the journal stay installed without a step to run; they are not part of the comparison.
    $status = array_values(array_filter($status, static fn (array $row): bool => ! in_array($row['migration'], PopulatedBaseline::RETIRED_JOURNAL, true)));

    return [
        'journal' => DB::table('migrations')->count() - $before,
        'written' => $sync['counts']['written'],
        'states' => array_column($status, 'state', 'migration'),
    ];
}

/** Compares the installation with the snapshot file part by part, so a failure names what changed. */
function relocationExpectSnapshot(array $snapshot, array $expected): void
{
    $snapshot = RelocationInstallation::withoutAddedAfterSnapshot($snapshot);

    foreach (['tables', 'functions', 'journal', 'wrappers', 'locators', 'fingerprints'] as $part) {
        $message = "populated.json [{$part}] differs";

        if ($part === 'functions' && $snapshot[$part] !== $expected[$part] && RelocationInstallation::engine() === 'pgsql') {
            $functions = DB::connection(RelocationInstallation::CONNECTION)->select(<<<'SQL'
select p.proname as name, pg_get_functiondef(p.oid) as definition,
       (select e.extname from pg_depend d join pg_extension e on e.oid = d.refobjid
        where d.classid = 'pg_proc'::regclass and d.objid = p.oid and d.deptype = 'e') as extension
from pg_proc p join pg_namespace n on n.oid = p.pronamespace
where n.nspname = current_schema() and p.prokind = 'f'
order by p.proname, pg_get_function_identity_arguments(p.oid)
SQL);
            $message .= "\nPostgreSQL function definitions: ".json_encode($functions, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        }

        expect($snapshot[$part])->toBe($expected[$part], $message);
    }
}

/** @return list<string> canonical receipt rows of a space */
function relocationReceipts(RelocationInstallation $installation, string $space): array
{
    $table = $installation->compiled->space($space)?->table('receipts') ?? throw new RuntimeException("No space [{$space}].");

    return PopulatedBaseline::canonicalRows(DB::connection(RelocationInstallation::CONNECTION), $table);
}

/**
 * The frozen accepted-P5.5 receipt case with the one later documented wire addition projected onto it: ADR 0014 adds
 * an optional `event_id` to node action and replay responses, the committed outbox event of the action. The frozen
 * receipt row already records that event as `delivery_intent_id`, so the expected id is derived from the baseline,
 * never from the run under test, and the response must still match the baseline exactly otherwise.
 *
 * @param  array{response: array{status: int, body: mixed}, replay: array{status: int, body: mixed}, receipts: list<string>}|null  $accepted
 * @return array<string, mixed>|null
 */
function relocationAcceptedReceiptCase(?array $accepted, string $owner): ?array
{
    if ($accepted === null || $owner !== 'poll') {
        return $accepted;
    }
    $intents = [];
    foreach ($accepted['receipts'] as $row) {
        $receipt = json_decode($row, true, flags: JSON_THROW_ON_ERROR);

        if (($receipt['operation'] ?? null) === 'extension.act') {
            $intents[] = $receipt['delivery_intent_id'] ?? null;
        }
    }

    if (count($intents) !== 1 || ! is_string($intents[0])) {
        throw new RuntimeException('The accepted poll case must record exactly one committed node action.');
    }
    foreach (['response', 'replay'] as $side) {
        if (! is_array($accepted[$side]['body']) || array_key_exists('event_id', $accepted[$side]['body'])) {
            throw new RuntimeException("The accepted poll {$side} already carries event_id; drop this projection.");
        }
        $accepted[$side]['body']['event_id'] = $intents[0];
    }

    return $accepted;
}

/**
 * The idempotent operation of a module, as its client sends it: status and body of the response.
 *
 * @return array{space: string, call: Closure(): array{status: int, body: mixed}}
 */
function relocationOperation(object $test, string $owner): array
{
    $request = static function (string $method, string $route, array $parameters, array $body, array $headers = []) use ($test): array {
        $response = $test->json($method, route($route, $parameters), $body, ['X-Chatom-Actor' => '1', ...$headers]);

        return ['status' => $response->status(), 'body' => $response->json()];
    };

    return match ($owner) {
        'poll' => ['space' => PopulatedBaseline::CRM, 'call' => static fn (): array => $request('POST', 'chatom.nodes.actions',
            ['message' => (string) PopulatedModules::DOCUMENTS['chatom.poll'], 'instance' => 'poll-2'],
            ['action_id' => 'vote', 'value' => 'A', 'idempotency_key' => 'relocation-poll', 'space' => PopulatedBaseline::CRM])],
        'forum' => ['space' => 'forum', 'call' => static fn (): array => $request('POST', 'chatom.forum.topics.store', [],
            ['title' => 'Relocation topic', 'body' => 'Written before the move'], ['X-Idempotency-Key' => 'relocation-topic'])],
        'attachments' => ['space' => PopulatedBaseline::CRM, 'call' => static function () use ($request): array {
            // The upload the client made before sending, validated and owned by the sender (one row, kept on replay).
            $staged = CrmAttachment::query()->firstOrCreate(['storage_key' => 'crm/relocation.pdf'], [
                'message_id' => null, 'channel_id' => '1', 'actor_type' => 'user', 'actor_id' => '1', 'state' => 'validated',
                'storage_driver' => 'flysystem', 'url' => 'staging', 'type' => 'document', 'size_bytes' => 128, 'name' => 'relocation.pdf',
            ]);

            return $request('POST', 'chatom.messages.store', ['channel' => '1'], [
                'body' => 'with a file', 'client_message_id' => 'relocation-file', 'space' => PopulatedBaseline::CRM,
                'attachments' => [['type' => 'document', 'url' => (string) $staged->getKey(), 'size_bytes' => 128, 'name' => 'relocation.pdf']],
            ]);
        }],
    };
}

/** Runs a queued job of the snapshot the way a worker does. */
function relocationRun(object $job): void
{
    app()->call([$job, 'handle']);
}

/** @return array<string, string> the snapshot file of every module queued job => its class */
function relocationJobFiles(): array
{
    $files = [];

    foreach (array_keys(RelocationJobs::discover()) as $class) {
        $files[RelocationJobs::file($class)] = $class;
    }

    return $files;
}

it('has a snapshot of every queued job of the modules and the core adapters', function (): void {
    $discovered = RelocationJobs::discover();

    expect(array_keys($discovered))->toBe(array_keys(RelocationJobs::factories()));

    foreach (relocationJobFiles() as $file => $class) {
        if (RelocationInstallation::capturing()) {
            file_put_contents(RelocationInstallation::FIXTURES.'/'.$file, serialize(RelocationJobs::factories()[$class]()));
        }

        $payload = (string) file_get_contents(RelocationInstallation::FIXTURES.'/'.$file);

        expect($payload)->toContain($class)
            ->and(unserialize($payload))->toBeInstanceOf($class);
    }
});

it('keeps the populated installation of the module through the relocation', function (string $owner): void {
    relocationFakes();
    $installation = $this->installation;
    $engine = RelocationInstallation::engine();

    // 1–2. A no-op install: nothing to migrate, no wrapper to write, nothing pending; the data as snapshotted.
    $install = relocationInstallCommands();
    expect($install['journal'])->toBe(0)
        ->and($install['written'])->toBe(0)
        ->and(array_filter($install['states'], static fn (string $state): bool => $state !== 'applied'))->toBe([]);

    $snapshot = $installation->historicalSnapshot();

    if (RelocationInstallation::capturing()) {
        RelocationInstallation::write('populated.json', $engine, RelocationInstallation::withoutAddedAfterSnapshot($snapshot));
    }
    relocationExpectSnapshot($snapshot, RelocationInstallation::read('populated.json')[$engine] ?? throw new RuntimeException("populated.json has no [{$engine}] snapshot."));

    // 3. The jobs queued before the move hydrate and run on the same space.
    foreach (relocationJobFiles() as $file => $class) {
        if (RelocationJobs::owner($class) !== $owner) {
            continue;
        }

        $job = unserialize((string) file_get_contents(RelocationInstallation::FIXTURES.'/'.$file));
        expect($job)->toBeInstanceOf($class);
        relocationRun($job);

        if ($job instanceof DeliverWebhook) {
            $delivery = DB::table('crm_chat_webhook_deliveries')->where('id', PopulatedModules::DELIVERY)->first();
            expect($delivery->status)->toBe('delivered', json_encode($delivery))
                ->and((int) $delivery->attempts)->toBe(1);
            Http::assertSentCount(1);
        }
    }

    // 4. The signing secret stored before the move decrypts with the same key and signs the same bytes.
    if ($owner === 'webhooks') {
        $secrets = [];

        foreach (['default', PopulatedBaseline::CRM] as $space) {
            $row = DB::table($installation->compiled->space($space)->table('webhook_endpoints'))->where('id', PopulatedModules::ENDPOINT)->first();
            $secret = app(WebhookSecretStore::class)->current(SpaceId::from($space), WebhookEndpointId::from((string) PopulatedModules::ENDPOINT));
            $secrets[$space] = [
                'endpoint' => PopulatedModules::ENDPOINT,
                'ciphertext' => $row->signing_secret,
                'key_version' => (int) $row->secret_version,
                'plaintext_sha256' => hash('sha256', $secret->reveal()),
                'signature' => app(WebhookSignature::class)->sign($secret, 'msg_relocation', 1759320000, '{"relocation":true}'),
            ];
        }

        if (RelocationInstallation::capturing()) {
            RelocationInstallation::write('secrets.json', null, $secrets);
        }
        expect($secrets)->toBe(RelocationInstallation::read('secrets.json'));
    }

    // 5. An idempotent operation of the module writes the receipt it wrote before the move and replays it.
    if (in_array($owner, ['poll', 'forum', 'attachments'], true)) {
        ['space' => $space, 'call' => $call] = relocationOperation($this, $owner);
        $first = $call();
        $receipts = relocationReceipts($installation, $space);
        $written = $installation->snapshot();
        $replay = $call();

        // The replay answers from the receipt with the resource as it is now (a topic reranked since shows it), never
        // a second resource: the same status, and not one row more anywhere.
        expect($first['status'])->toBeLessThan(300, json_encode($first['body']))
            ->and($replay['status'])->toBe($first['status'])
            ->and(relocationReceipts($installation, $space))->toBe($receipts)
            ->and($installation->snapshot()['tables'])->toBe($written['tables']);

        $recorded = ['response' => $first, 'replay' => $replay, 'receipts' => $receipts];

        if (RelocationInstallation::capturing()) {
            $all = is_file(RelocationInstallation::FIXTURES.'/receipts.json') ? RelocationInstallation::read('receipts.json') : [];
            $all[$engine][$owner] = $recorded;
            RelocationInstallation::write('receipts.json', null, $all);
        }
        expect($recorded)->toBe(relocationAcceptedReceiptCase(RelocationInstallation::read('receipts.json')[$engine][$owner] ?? null, $owner));
    }

    // 6. A new operation on the bigint space crm: it changes the rows of crm only.
    $before = $installation->snapshot()['tables'];
    $message = app(MessageService::class)->send(new SendMessageInput(
        channelId: '1', sender: app(RelocationActors::class)->resolveById(1), body: 'after the move', space: PopulatedBaseline::CRM,
    ));
    $after = $installation->snapshot()['tables'];
    $changed = array_keys(array_filter($after, static fn (array $table, string $key): bool => $table !== $before[$key], ARRAY_FILTER_USE_BOTH));

    expect($message->getTable())->toBe('crm_posts')
        ->and($after['crm.messages']['count'])->toBe($before['crm.messages']['count'] + 1)
        ->and(array_filter($changed, static fn (string $key): bool => ! str_starts_with($key, PopulatedBaseline::CRM.'.')))->toBe([]);

    // 7. Unregister and register again over the populated database: nothing is dropped or run twice. The application
    // is built without the owner's provider (package discovery is off), so its definitions are compiled without the
    // owner's component, as on a host that listed the package in `dont-discover`.
    if (! array_key_exists($owner, RELOCATION_PROVIDERS)) {
        return;
    }
    [$provider, $component] = RELOCATION_PROVIDERS[$owner];
    $populated = $installation->snapshot();

    $this->rebootRelocation($installation, [$provider]);
    relocationClock();
    relocationFakes();
    expect($this->app->getProviders($provider))->toBe([]);

    if ($component !== null) {
        expect($this->app->make(CompiledSchema::class)->components)->not->toHaveKey($component);
    }
    $off = relocationInstallCommands();
    $notApplied = array_filter($off['states'], static fn (string $state): bool => $state !== 'applied');
    // A package that declares a space of its own (forum): every journal row of that space, whichever component wrote it.
    $pattern = $owner === 'forum'
        ? '/^\d{4}_\d{2}_\d{2}_\d{6}_chatom_forum_[a-z0-9_]+$/'
        : '/^\d{4}_\d{2}_\d{2}_\d{6}_chatom_[a-z0-9_]+_'.$component.'_[a-z0-9_]+$/';
    $owned = array_filter(array_keys($off['states']), static fn (string $migration): bool => $component !== null
        && preg_match($pattern, $migration) === 1);

    // Exactly the steps of the owner's component (forum: of its space) are unregistered, the commands exit 0, and the
    // rows, the ledger (the registry included) and the files stay as they were.
    expect($off['journal'])->toBe(0)
        ->and($installation->snapshot())->toBe($populated)
        ->and(array_keys($notApplied))->toEqualCanonicalizing(array_values($owned))
        ->and(array_values(array_unique($notApplied)))->toBe($owned === [] ? [] : ['unregistered']);

    if ($owner === 'webhooks') {
        // A job of the unregistered package ends without an effect; the delivery stays pending for the retry after it is registered again.
        relocationRun(new DeliverWebhook((string) PopulatedModules::DELIVERY, SpaceId::from('default')));
        expect(DB::table('chatom_webhook_deliveries')->where('id', PopulatedModules::DELIVERY)->value('status'))->toBe('pending');
        Http::assertNothingSent();
    }

    $this->rebootRelocation($installation, null);
    relocationClock();
    relocationFakes();
    expect($this->app->getProviders($provider))->toHaveCount(1);
    $on = relocationInstallCommands();

    expect($on['journal'])->toBe(0)
        ->and(array_filter($on['states'], static fn (string $state): bool => $state !== 'applied'))->toBe([])
        ->and($installation->snapshot())->toBe($populated);

    // The package reads its rows again through its own code.
    match ($owner) {
        'attachments' => expect(CrmAttachment::query()->findOrFail(2)->storage_key)->toBe('crm/v.ogg'),
        'webhooks' => expect(app(WebhookSecretStore::class)->current(SpaceId::from(PopulatedBaseline::CRM), WebhookEndpointId::from((string) PopulatedModules::ENDPOINT))->reveal())->toStartWith('whsec_'),
        default => expect($this->json('GET', route('chatom.messages.show', ['message' => (string) PopulatedModules::DOCUMENTS[match ($owner) {
            'poll' => 'chatom.poll', 'voice-message' => 'chatom.voice-message', default => 'chatom.image',
        }]]), ['space' => PopulatedBaseline::CRM], ['X-Chatom-Actor' => '1'])->status())->toBe(200),
    };
})->with(['attachments', 'webhooks', 'poll', 'voice-message', 'forum', 'core-adapters']);

test('frozen relocation baselines refuse current-source recapture', function (): void {
    putenv('CHATOM_RELOCATION_CAPTURE=1');

    try {
        expect(fn () => RelocationInstallation::capturing())->toThrow(RuntimeException::class, 'Frozen relocation baselines are immutable');
    } finally {
        putenv('CHATOM_RELOCATION_CAPTURE');
    }
});

test('historical projection refuses to discard data in a forward step', function (string $addition, string $diagnostic): void {
    $connection = DB::connection(RelocationInstallation::CONNECTION);
    $compiled = $this->installation->compiled;

    match ($addition) {
        'attachment position' => $connection->table($compiled->space('default')->table('attachments'))->update(['position' => 0]),
        'forum read frontier' => $connection->table($compiled->space('forum')->table('topic_user_state'))->insert([
            'channel_id' => '00000000-0000-7000-8000-000000000101', 'member_type' => 'user', 'member_id' => '1',
            'last_seen_message_id' => '00000000-0000-7000-8000-000000000102',
        ]),
        'private deletion marker' => $connection->table($compiled->space('default')->table('message_hides'))->insert([
            'message_id' => 1, 'actor_type' => 'user', 'actor_id' => '1', 'created_at' => RELOCATION_AT,
        ]),
    };

    expect(fn () => $this->installation->historicalSnapshot())->toThrow(RuntimeException::class, $diagnostic);
})->with([
    'attachment position' => ['attachment position', 'requires NULL [default.attachments.position]'],
    'forum read frontier' => ['forum read frontier', 'requires NULL [forum.topic_user_state.last_seen_message_id]'],
    'private deletion marker' => ['private deletion marker', 'requires an empty [default.message_hides]'],
]);

test('historical projection still compares unreviewed columns and current snapshots retain every forward field', function (): void {
    $installation = $this->installation;
    $full = $installation->snapshot();
    $historical = $installation->historicalSnapshot();
    expect($full['tables'])->toHaveKeys(['default.message_hides', 'crm.message_hides', 'forum.message_hides'])
        ->and($historical['tables'])->not->toHaveKey('default.message_hides')
        ->and($full['tables']['default.attachments']['ddl'])->not->toBe($historical['tables']['default.attachments']['ddl']);

    $connection = DB::connection(RelocationInstallation::CONNECTION);
    $connection->getSchemaBuilder()->table($installation->compiled->space('default')->table('attachments'), static function (Blueprint $table): void {
        $table->string('unreviewed_column')->nullable();
    });
    $changed = $installation->historicalSnapshot();
    expect($changed['tables']['default.attachments']['rows'])->not->toBe($historical['tables']['default.attachments']['rows'])
        ->and($changed['tables']['default.attachments']['ddl'])->not->toBe($historical['tables']['default.attachments']['ddl']);
});
