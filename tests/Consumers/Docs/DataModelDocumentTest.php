<?php

declare(strict_types=1);

use Acme\Board\BoardServiceProvider;
use Acme\Threads\ThreadsServiceProvider;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Tests\TestCase;

require_once dirname(__DIR__, 3).'/scripts/docs/data-model-document.php';

abstract class DataModelDocumentTestCase extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), ThreadsServiceProvider::class, BoardServiceProvider::class];
    }
}

uses(DataModelDocumentTestCase::class);

pest()->group('database-free');

it('documents the tables of a package in a newly offered space', function (): void {
    ChatomConfig::override(['acme-board.threads' => true, 'acme-threads.channel_types' => ['board_topic']]);
    $compiled = resolve(CompiledSchema::class);
    [$document, $tables] = chatomDataModelDocument($compiled);

    $space = $compiled->space('board') ?? throw new LogicException('Board fixture space is missing');

    expect($document)->toContain('Board space', 'acme_board_topics', 'acme_thread_nodes', 'acme_thread_subjects')
        ->and(array_column($tables, 'name'))->toContain($space->databaseTable('acme_thread_nodes'));
});

it('documents a new component in an existing space without filtering by that spaces owner', function (): void {
    ChatomConfig::override(['acme-board.threads' => false, 'chatom-forum.features' => ['acme_threads' => true]]);
    $compiled = resolve(CompiledSchema::class);
    [$document, $tables] = chatomDataModelDocument($compiled);
    $space = $compiled->space('forum') ?? throw new LogicException('Forum fixture space is missing');
    $nodes = $space->databaseTable('acme_thread_nodes');

    expect($document)->toContain('Forum space', '#### `'.$nodes.'`')
        ->and(array_column($tables, 'name'))->toContain($nodes);
});
