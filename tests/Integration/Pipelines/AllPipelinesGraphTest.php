<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;

it('prints all 20 pipelines and matches every new operation to the approved catalog', function (): void {
    expect(Artisan::call('chatom:pipelines'))->toBe(0);
    $output = Artisan::output();
    $golden = __DIR__.'/all.txt';

    if (getenv('UPDATE_PIPELINE_GOLDEN') === '1') {
        file_put_contents($golden, $output);
    }
    expect($output)->toBe(file_get_contents($golden));
    $actual = [];
    foreach (array_filter(explode("\n", trim($output))) as $line) {
        [$operation, $phase, $id] = preg_split('/\s+/', trim($line));
        $actual[$operation][] = $phase.':'.$id;
    }
    $catalog = [
        'channel.archive' => ['authorize:core.authorize-channel', 'lock:core.lock-channel-transition', 'reauthorize:core.reauthorize-channel', 'persist:core.persist-channel-archive', 'record:core.record-outbox', 'after_commit:core.dispatch-events'],
        'channel.create' => ['validate:core.validate-channel-type', 'persist:core.persist-channel', 'record:core.record-outbox', 'after_commit:broadcasting.publish-member-added', 'after_commit:core.dispatch-events'],
        'channel.delete' => ['authorize:core.authorize-channel', 'lock:core.lock-channel-transition', 'reauthorize:core.reauthorize-channel', 'persist:core.persist-channel-delete', 'record:core.record-outbox', 'after_commit:core.dispatch-events'],
        'channel.open-direct' => ['validate:core.validate-direct', 'persist:core.persist-direct', 'record:core.record-outbox', 'after_commit:broadcasting.publish-member-added', 'after_commit:core.dispatch-events'],
        'channel.unarchive' => ['authorize:core.authorize-channel', 'lock:core.lock-channel-transition', 'reauthorize:core.reauthorize-channel', 'persist:core.persist-channel-unarchive', 'record:core.record-outbox', 'after_commit:core.dispatch-events'],
        'channel.update' => ['authorize:core.authorize-channel', 'lock:core.lock-channel-transition', 'reauthorize:core.reauthorize-channel', 'persist:core.persist-channel-update', 'record:core.record-outbox', 'after_commit:core.dispatch-events'],
        'member.add' => ['authorize:core.authorize-membership', 'lock:core.lock-membership', 'reauthorize:core.reauthorize-membership', 'persist:core.persist-membership-add', 'record:core.record-outbox', 'after_commit:broadcasting.publish-member-added', 'after_commit:core.dispatch-events'],
        'member.change-role' => ['authorize:core.authorize-membership', 'lock:core.lock-membership', 'reauthorize:core.reauthorize-membership', 'persist:core.persist-membership-change-role', 'record:core.record-outbox', 'after_commit:core.dispatch-events'],
        'member.mute' => ['authorize:core.authorize-membership', 'lock:core.lock-membership', 'reauthorize:core.reauthorize-membership', 'persist:core.persist-membership-mute', 'record:core.record-outbox', 'after_commit:core.dispatch-events'],
        'member.remove' => ['authorize:core.authorize-membership', 'lock:core.lock-membership', 'reauthorize:core.reauthorize-membership', 'persist:core.persist-membership-remove', 'record:core.record-outbox', 'after_commit:broadcasting.publish-member-removed', 'after_commit:core.dispatch-events'],
        'member.unmute' => ['authorize:core.authorize-membership', 'lock:core.lock-membership', 'reauthorize:core.reauthorize-membership', 'persist:core.persist-membership-unmute', 'record:core.record-outbox', 'after_commit:core.dispatch-events'],
        'message.delete' => ['authorize:core.authorize-delete', 'lock:core.lock-message', 'reauthorize:core.reauthorize-delete', 'persist:core.persist-delete', 'project:core.mark-retention', 'record:core.record-outbox', 'after_commit:broadcasting.publish-message-deleted', 'after_commit:forum.project-search', 'after_commit:core.dispatch-events'],
        'message.edit' => ['prepare:core.resolve-document', 'authorize:core.authorize-edit', 'validate:core.validate-edit', 'lock:core.lock-message', 'reauthorize:core.reauthorize-edit', 'persist:core.persist-edit', 'project:core.reconcile-nodes', 'record:core.record-outbox', 'after_commit:broadcasting.publish-message-updated', 'after_commit:forum.project-search', 'after_commit:core.dispatch-events'],
        'node.act' => ['authorize:core.authorize-interaction', 'validate:core.resolve-node', 'lock:core.lock-channel', 'reauthorize:core.reauthorize-interaction', 'persist:core.apply-node-action', 'record:core.record-outbox', 'after_commit:broadcasting.publish-extension-updated', 'after_commit:core.dispatch-events'],
        'pin.add' => ['authorize:core.authorize-pin', 'lock:core.lock-pin', 'reauthorize:core.reauthorize-pin', 'persist:core.persist-pin', 'record:core.record-outbox', 'after_commit:core.dispatch-events'],
        'pin.remove' => ['authorize:core.authorize-pin', 'lock:core.lock-pin', 'reauthorize:core.reauthorize-pin', 'persist:core.persist-pin', 'record:core.record-outbox', 'after_commit:core.dispatch-events'],
        'reaction.add' => ['authorize:core.authorize-reaction', 'lock:core.lock-reaction', 'reauthorize:core.reauthorize-reaction', 'persist:core.persist-reaction', 'record:core.record-outbox', 'after_commit:broadcasting.publish-reaction-added', 'after_commit:core.dispatch-events'],
        'reaction.remove' => ['authorize:core.authorize-reaction', 'lock:core.lock-reaction', 'reauthorize:core.reauthorize-reaction', 'persist:core.persist-reaction', 'record:core.record-outbox', 'after_commit:broadcasting.publish-reaction-removed', 'after_commit:core.dispatch-events'],
        'read.mark' => ['lock:core.lock-reader', 'persist:core.advance-watermark', 'record:core.record-outbox', 'after_commit:broadcasting.publish-messages-read', 'after_commit:core.dispatch-events'],
    ];
    $expectedIds = array_keys($catalog);
    $expectedIds[] = 'message.send';
    expect(array_keys($actual))->toHaveCount(20)->toEqualCanonicalizing($expectedIds);
    foreach ($catalog as $operation => $stages) {
        expect($actual[$operation])->toBe($stages);
    }
});
