<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Tests\Fixtures\Plugins\GraphSnapshot;

pest()->group('database-free');

it('preserves the complete root application plugin graph captured before the refactor', function (): void {
    $graph = app(RuntimeDefinitions::class)->plugins;
    $golden = dirname(__DIR__, 2).'/Fixtures/Plugins/compiled-graph.json';

    if (getenv('UPDATE_PLUGIN_GRAPH_GOLDEN') === '1') {
        file_put_contents($golden, GraphSnapshot::encode($graph));
    }

    expect($graph->order)->toContain('chatom.attachments', 'chatom.broadcasting', 'chatom.forum', 'chatom.poll', 'chatom.voice-message', 'chatom.webhooks')
        ->and(GraphSnapshot::encode($graph))->toBe(file_get_contents($golden));
});
