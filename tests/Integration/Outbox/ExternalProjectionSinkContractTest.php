<?php

declare(strict_types=1);

use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\DefinitionsCodec;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Messages\Contracts\SearchDriver;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\SearchQuery;
use Chatom\Messages\Data\SearchResult;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Plugins\Plugins;
use Chatom\Search\Data\SearchProjectionDefinition;
use Chatom\Search\Data\SearchProjectionMutation;
use Chatom\Search\Enums\ProjectionMutationKind;
use Chatom\Search\Enums\ProjectionWriteResult;
use Chatom\Search\Exceptions\ProjectionContentConflict;
use Chatom\Search\SearchProjectionSource;
use Chatom\Search\SearchProjectionWriter;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Fixtures\Search\AtomicSearchSink;
use Chatom\Tests\Fixtures\Search\SearchSinkPlugin;
use Chatom\Tests\Support\Composition\ForumPortFixture;
use Symfony\Component\Process\Process;

function searchMutation(int $revision, ProjectionMutationKind $kind = ProjectionMutationKind::Upsert, int $generation = 1, string $body = 'safe'): SearchProjectionMutation
{
    return new SearchProjectionMutation('test.search', 'document', SpaceId::from('forum'), null,
        $generation, $revision, $kind, $kind === ProjectionMutationKind::Delete ? [] : ['body' => $body], 'delivery-'.$revision);
}

it('exposes a transaction scoped projection source and explicit writer destination', function (): void {
    ForumPortFixture::configure();
    ChatomConfig::resetFixtures(app());
    Plugins::add(app(), SearchSinkPlugin::class);
    $topic = ForumPortFixture::topic();
    $space = SpaceId::from('forum');
    $id = MessageId::from((string) $topic->first_message_id);
    expect(fn () => app(SearchProjectionSource::class)->find($space, $id))->toThrow(LogicException::class, 'SEARCH_PROJECTION_TRANSACTION_REQUIRED');
    $snapshot = app(SpaceTransactions::class)->run($space, fn () => app(SearchProjectionSource::class)->find($space, $id));
    expect($snapshot->id)->toEqual($id);
    ChatomConfig::override(['chatom.search_projection.destination' => null]);
    expect(app(SearchProjectionWriter::class)->definition())->toBeNull();
    ChatomConfig::override(['chatom.search_projection.destination' => 'test.search']);
    expect(app(SearchProjectionWriter::class)->definition()->destinationId)->toBe('test.search');
});

it('rejects a reader-only sink and rejects a configured destination without its explicit descriptor before writes', function (): void {
    $reader = new class implements SearchDriver
    {
        public function search(SearchQuery $query): SearchResult
        {
            return new SearchResult([]);
        }
    };
    $proofObservations = [];
    expect(ConformanceProofControl::observeException(fn () => new SearchProjectionDefinition('test.search', $reader::class, 1), $proofObservations, 'reader-definition'))
        ->toThrow(InvalidArgumentException::class, 'SEARCH_PROJECTION_SINK_REQUIRED');
    ForumPortFixture::configure();
    $topic = ForumPortFixture::topic();
    $topic->refresh()->forceFill(['needs_rerank' => false])->save();
    $connection = $topic->getConnection();
    $messages = $connection->table('chatom_forum_messages')->count();
    ChatomConfig::set('chatom.search_projection.destination', 'reader-only');
    expect(ConformanceProofControl::observeException(fn () => app(RuntimeDefinitions::class), $proofObservations, 'runtime-definitions'))->toThrow(InvalidConfigurationException::class, 'SEARCH_PROJECTION_SINK_REQUIRED');
    expect(ConformanceProofControl::observeException(fn () => ForumPortFixture::post($topic, 'rejected before any write'), $proofObservations, 'post-before-write'))
        ->toThrow(InvalidConfigurationException::class, 'SEARCH_PROJECTION_SINK_REQUIRED');
    expect($connection->table('chatom_forum_topics')->where('channel_id', $topic->channel_id)->value('needs_rerank'))->toBeFalsy()
        ->and($connection->table('chatom_forum_messages')->count())->toBe($messages);
    ChatomConfig::set('chatom.search_projection.destination', null);
    expect((new ReflectionClass(SearchDriver::class))->getMethods())->toHaveCount(1);
    expect((new ReflectionClass(SearchDriver::class))->getMethods()[0]->name)->toBe('search');
    ConformanceProofControl::verifyExceptions('tests/Integration/Outbox/ExternalProjectionSinkContractTest.php::rejects a reader-only sink and rejects a configured destination without its explicit descriptor before writes', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('caches explicit sink definitions without constructing runtime adapters', function (): void {
    $graph = (new PluginGraphCompiler)->compile([SearchSinkPlugin::class]);
    $decoded = (new DefinitionsCodec)->decode((new DefinitionsCodec)->encode($graph));
    expect($decoded->searchProjections['test.search'])->toEqual(new SearchProjectionDefinition('test.search', AtomicSearchSink::class, 1));
});

it('retains delete tombstones and refuses delayed upserts even after the acknowledgement is lost', function (): void {
    $proofObservations = [];
    $sink = new AtomicSearchSink;
    $sink->loseResponse = true;
    expect(ConformanceProofControl::observeException(fn () => $sink->apply(searchMutation(2, ProjectionMutationKind::Delete)), $proofObservations, 'attempt-1'))->toThrow(RuntimeException::class);
    expect($sink->apply(searchMutation(2, ProjectionMutationKind::Delete)))->toBe(ProjectionWriteResult::AlreadyApplied)
        ->and($sink->apply(searchMutation(1)))->toBe(ProjectionWriteResult::Superseded)
        ->and($sink->row('document')['kind'])->toBe('delete')
        ->and($sink->row('document')['document'])->toBe('[]');
    ConformanceProofControl::verifyExceptions('tests/Integration/Outbox/ExternalProjectionSinkContractTest.php::retains delete tombstones and refuses delayed upserts even after the acknowledgement is lost', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('rejects changed content at an equal version and fences previous generations', function (): void {
    $sink = new AtomicSearchSink;
    expect($sink->apply(searchMutation(10)))->toBe(ProjectionWriteResult::Applied)
        ->and($sink->apply(searchMutation(10)))->toBe(ProjectionWriteResult::AlreadyApplied)
        ->and(fn () => $sink->apply(searchMutation(10, body: 'changed')))->toThrow(ProjectionContentConflict::class);
    expect($sink->apply(searchMutation(1, generation: 2)))->toBe(ProjectionWriteResult::Applied)
        ->and($sink->apply(searchMutation(999, ProjectionMutationKind::Delete)))->toBe(ProjectionWriteResult::Superseded)
        ->and($sink->row('document')['generation'])->toBe(2);
    expect($sink->apply(new SearchProjectionMutation('test.search', 'another-old-document', SpaceId::from('forum'), null,
        1, 999, ProjectionMutationKind::Upsert, ['body' => 'from retired incarnation'], 'late-old-generation')))
        ->toBe(ProjectionWriteResult::Superseded)->and($sink->row('another-old-document'))->toBe([]);
    expect(fn () => new SearchProjectionMutation('test.search', 'document', SpaceId::from('forum'), null,
        2, 2, ProjectionMutationKind::Delete, ['body' => 'unsafe'], 'delete'))->toThrow(InvalidArgumentException::class);
});

it('keeps identical logical document identities separate across tenant and space namespaces', function (): void {
    $sink = new AtomicSearchSink;
    foreach ([['A', 'forum'], ['B', 'forum'], ['A', 'other']] as [$tenant, $space]) {
        $sink->apply(new SearchProjectionMutation('test.search', 'same', SpaceId::from($space), TenantKey::from($tenant),
            1, 1, ProjectionMutationKind::Upsert, ['body' => $tenant.':'.$space], 'same'));
    }
    expect($sink->database->query('SELECT COUNT(*) FROM documents')->fetchColumn())->toBe(3)
        ->and($sink->row('same', tenant: 'A')['document'])->toBe('{"body":"A:forum"}');
});

it('atomically fences two independent workers racing an upsert against a newer tombstone', function (): void {
    $directory = getcwd().'/var/quality/p3-5';

    if (! is_dir($directory)) {
        mkdir($directory, 0777, true);
    }
    $path = tempnam($directory, 'destination-');
    $barrier = $path.'.start';
    $sink = new AtomicSearchSink($path);
    $workers = [];

    try {
        foreach ([[1, 'upsert', ['body' => 'old']], [2, 'delete', []]] as [$revision, $kind, $document]) {
            $process = new Process([PHP_BINARY, 'tests/Fixtures/Search/worker.php', $path,
                json_encode(['generation' => 1, 'revision' => $revision, 'kind' => $kind, 'document' => $document], JSON_THROW_ON_ERROR), $barrier], getcwd());
            $process->setTimeout(20)->start();
            $workers[] = $process;
        }
        foreach ($workers as $process) {
            expect(str_contains($process->getOutput(), 'ready')
                || $process->waitUntil(static fn () => str_contains($process->getOutput(), 'ready')))->toBeTrue($process->getErrorOutput());
        }
        touch($barrier);
        foreach ($workers as $process) {
            expect($process->wait())->toBe(0, $process->getErrorOutput());
        }
        expect($sink->row('race')['revision'])->toBe(2)->and($sink->row('race')['kind'])->toBe('delete');
        // The stale upsert may win or lose the lock race (Applied or Superseded); only the tombstone fence is deterministic.
        $results = array_map(static fn (Process $worker): string => basename(str_replace("\n", '/', rtrim($worker->getOutput()))), $workers);
        $final = ['revision' => $sink->row('race')['revision'], 'kind' => $sink->row('race')['kind'], 'document' => $sink->row('race')['document']];
        ConformanceProofControl::verify('tests/Integration/Outbox/ExternalProjectionSinkContractTest.php::atomically fences two independent workers racing an upsert against a newer tombstone', 'external-projection-sink-race/v1', [
            'exit_codes' => array_map(static fn (Process $worker): ?int => $worker->getExitCode(), $workers),
            'tombstone_worker_result' => $results[1], 'stale_upsert_result_in_domain' => in_array($results[0], ['applied', 'superseded'], true) ? 'applied-or-superseded' : $results[0],
            'final_row' => $final,
            'outcome' => $final['kind'] === 'delete' && $final['revision'] === 2 ? 'rejected' : 'accepted', 'diagnostic' => json_encode($final, JSON_THROW_ON_ERROR)], $this->dataName() === '' ? null : $this->dataName());
    } finally {
        foreach ($workers as $process) {
            if ($process->isRunning()) {
                $process->stop();
            }
        }

        if (is_file($barrier)) {
            unlink($barrier);
        }
        unlink($path);
    }
});
