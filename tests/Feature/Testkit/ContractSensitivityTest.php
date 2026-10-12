<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

// Invoke the actual inherited checks in isolated Pest processes. A setup error (exit 2)
// or a missing test must never count as sensitivity (the required result is exit 1).
it('rejects a deliberately broken contract', function (string $fixture, string $method, string $diagnostic): void {
    $root = dirname(__DIR__, 3);
    $process = new Process([PHP_BINARY, $root.'/vendor/bin/pest', 'tests/Fixtures/Plugins/Contracts/'.$fixture.'.php', '--filter', $method, '--colors=never'], $root, ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:']);
    $process->setTimeout(30);
    $process->run();
    expect($process->getExitCode())->toBe(1, $process->getOutput().$process->getErrorOutput());
    expect($process->getOutput())->toContain($diagnostic);
})->with([
    'compile' => ['CompileFailureTest', 'test_plugin_graph_compiles', 'PLUGIN_DUPLICATE_CONTRIBUTION'],
    'round-trip' => ['RoundTripFailureTest', 'test_round_trip', 'Failed asserting'],
    'invalid reject' => ['InvalidFailureTest', 'test_invalid_rejected', 'Invalid payload was accepted'],
    'upgrade chain' => ['UpgradeFailureTest', 'test_upgrade_chain', 'Failed asserting'],
    'child table / ID strategy' => ['SchemaFailureTest', 'test_schema_two_spaces_up_down_doctor_clean', 'Schema doctor found drift'],
    'idempotent handler' => ['HandlerFailureTest', 'test_same_action_key_replays', 'Replay wrote additional effects'],
    'unauthorized handler' => ['HandlerFailureTest', 'test_unauthorized_writes_nothing', 'An unauthorized action produced effects'],
    'handler hides a visible refusal' => ['HandlerHiddenRefusalFailureTest', 'test_unauthorized_writes_nothing', 'status its channel visibility calls for'],
    'unauthorized operation' => ['OperationFailureTest', 'test_unauthorized_writes_nothing', 'An unauthorized operation produced effects'],
    'viewer projection' => ['ProjectionFailureTest', 'test_viewer_projection_hides_foreign_state', 'Failed asserting'],
    'config cache' => ['CacheFailureTest', 'test_config_cache_round_trip', 'Config cache round trip failed'],
    'namespace boundary' => ['NamespaceFailureTest', 'test_namespace_boundary', 'PLUGIN_FOREIGN_NAMESPACE'],
    'stage fact' => ['StageFailureTest', 'test_stage_handles_context', 'Failed asserting'],
]);
