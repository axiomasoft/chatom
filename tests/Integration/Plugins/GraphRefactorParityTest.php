<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Tests\Fixtures\Plugins\GraphSnapshot;

pest()->group('database-free');

it('preserves the complete root application plugin graph captured before the refactor', function (): void {
    $graph = app(RuntimeDefinitions::class)->plugins;

    expect($graph->order)->toContain('chatom.attachments', 'chatom.broadcasting', 'chatom.forum', 'chatom.poll', 'chatom.voice-message', 'chatom.webhooks')
        ->and(GraphSnapshot::encode($graph))->toBe(file_get_contents(dirname(__DIR__, 2).'/Fixtures/Plugins/compiled-graph.json'));
});
