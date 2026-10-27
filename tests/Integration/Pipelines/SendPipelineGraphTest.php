<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;

pest()->group('database-free');

it('prints the approved send graph with all companion contributions', function (): void {
    expect(Artisan::call('chatom:pipelines', ['operation' => 'message.send']))->toBe(0);
    $output = Artisan::output();
    $golden = __DIR__.'/message.send.txt';

    if (getenv('UPDATE_PIPELINE_GOLDEN') === '1') {
        file_put_contents($golden, $output);
    }

    expect($output)->toBe(file_get_contents($golden));
    $ids = array_map(static fn (string $line): string => preg_split('/\s+/', trim($line))[2], array_filter(explode("\n", trim($output))));
    expect($ids)->toBe([
        'core.resolve-document', 'core.authorize-sender', 'core.validate-content', 'core.validate-length',
        'core.validate-references', 'core.parse-mentions', 'attachments.validate', 'core.content-filters', 'forum.content-limits',
        'core.validate-final-content', 'core.validate-final-length', 'core.validate-final-references', 'core.validate-final-mentions', 'core.rate-limit', 'core.lock-channel', 'core.reauthorize-sender', 'core.capture-push-policy', 'core.persist-message',
        'core.persist-mentions', 'attachments.persist', 'core.attach-nodes', 'forum.mark-rerank', 'forum.project-search', 'core.record-outbox', 'core.record-offline-push',
        'broadcasting.publish-message-created', 'core.notify-offline',
        'core.dispatch-events', 'agents.trigger',
    ]);
});
