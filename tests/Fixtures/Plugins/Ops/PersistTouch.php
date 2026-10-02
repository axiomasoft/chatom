<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Ops;

use Chatom\Operations\Internal\Pipeline\Facts\OutboxIntents;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Outbox\Enums\OutboxEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Writes the plugin row and one outbox intent. Test harness only: plugins have no public outbox intent API before
 * the event-family envelope (PLAN3.P10.1), so the fixture uses the core collector to prove the envelope.
 */
final class PersistTouch implements Stage
{
    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        assert($command instanceof TouchCommand);
        $id = (string) Str::uuid7();
        DB::connection($context->connection())->table('ops_touches')->insert(['id' => $id, 'label' => $command->label]);
        OutboxIntents::of($context)->add(OutboxEvent::ExtensionUpdated, 'ops.touch:'.$id, ['touch' => $id]);
        $context->put(new Touched($id));

        if ($command->failAfterWrite) {
            throw new RuntimeException('Touch failed after the write.');
        }
    }
}
