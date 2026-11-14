<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 3).'/scripts/consumer-matrix-rows.php';
require_once dirname(__DIR__, 3).'/scripts/package-source-hash.php';
require_once dirname(__DIR__, 3).'/tests/Consumer/lifecycle-rules.php';

function lifecycleProcess(string $script, string $command): Process
{
    $process = new Process(['bash', '-c', 'source '.$script.'; '.$command], dirname(__DIR__, 3));
    $process->setTimeout(30);
    $process->run();

    return $process;
}

function lifecycleCatalogue(): array
{
    $path = dirname(__DIR__, 3).'/tests/Consumer/core-minimum-catalogue.json';

    return json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
}

it('routes installed and lifecycle server matrix rows through the same isolated database wrapper', function (): void {
    foreach (['cell-php84-l13-pgsql-core' => 'pgsql', 'cell-php84-l13-pgsql-full' => 'pgsql', 'cell-php84-l13-mysql-forum-lifecycle' => 'mysql'] as $row => $engine) {
        $process = lifecycleProcess('scripts/test-consumer-db.sh', 'consumer_db_row_engine '.$row);
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
            ->and(trim($process->getOutput()))->toBe($engine);
    }
    foreach (['cell-php84-l13-sqlite-core', 'unknown-row'] as $row) {
        $process = lifecycleProcess('scripts/test-consumer-db.sh', 'consumer_db_row_engine '.$row);
        expect($process->getExitCode())->toBe(1)->and(trim($process->getOutput()))->toBe('');
    }
});

function lifecycleCoreObservation(): array
{
    return [
        'forum_class' => false,
        'forum_provider' => false,
        'forum_routes' => [],
        'forum_schema' => false,
        'doctor_errors' => 0,
        'core_message_id' => 'message-1',
        'core_channel_id' => 'channel-1',
        'core_body_sha256' => hash('sha256', 'consumer lifecycle core'),
        'definitions_digest' => str_repeat('a', 64),
        'default_core_schema_sha256' => str_repeat('b', 64),
        'core_route_contract_sha256' => str_repeat('c', 64),
    ];
}

function lifecycleForumContent(): array
{
    return [
        'topic_slug' => 'lifecycle-topic',
        'topic_channel_id' => 'forum-channel-1',
        'first_message_id' => 'forum-message-1',
        'first_post_sha256' => hash('sha256', 'first post'),
        'forum_channel_id' => 'forum-channel-1',
        'forum_message_id' => 'forum-message-1',
        'forum_message_sha256' => hash('sha256', 'first post'),
    ];
}

/** @return array<string, array<string, mixed>> */
function lifecycleSequenceObservations(): array
{
    $core = lifecycleCoreObservation();
    $installed = array_merge($core, [
        'forum_class' => true,
        'topic_slug' => 'lifecycle-topic',
        'forum_space' => 'forum',
        'definitions_digest' => str_repeat('d', 64),
        'route_contract_sha256' => str_repeat('e', 64),
        'journal' => ['2026_10_01_000405_create_topics'],
        'forum_tables' => ['forum' => ['chatom_forum_topics'], 'core' => ['chatom_forum_channels']],
        'forum_core_channel_rows' => 1,
        'forum_content' => lifecycleForumContent(),
        'registry' => [['space' => 'forum', 'component' => 'core', 'migration' => 'core-step', 'tables' => ['channels']]],
        'topic_present' => true,
    ]);
    $retained = array_merge($installed, [
        'forum_class' => false,
        'forum_schema_state' => 'unregistered',
    ]);

    return [
        'core-only' => $core,
        'forum-installed' => $installed,
        'cache-parity' => $installed,
        'disabled-retain' => $retained,
        'code-removed' => array_merge($retained, [
            'schema_warning' => 'SCHEMA_COMPONENT_UNREGISTERED: package not registered',
            'stale_route_cache' => 'chatom.forum.topics.index',
            'active_route_names' => ['chatom.messages.index'],
        ]),
        'reinstalled' => array_merge($installed, ['migrate_output' => 'Nothing to migrate.']),
        'uninstall-component' => array_merge($installed, [
            'forum_owned_tables_present' => false,
            'forum_core_tables_present' => true,
            'dependent_uninstall_failed' => true,
            'dependent_registry_unchanged' => true,
        ]),
        'core-after-removal' => $core,
        'fresh-reinstall' => array_merge($installed, [
            'topic_present' => false,
            'forum_owned_tables_present' => true,
            'forum_core_tables_present' => true,
        ]),
    ];
}

test('proves forum lifecycle tooling from the packed archive without a monorepo source fallback', function (): void {
    $directory = sys_get_temp_dir().'/chatom-lifecycle-tooling-'.bin2hex(random_bytes(4));
    mkdir($directory);
    file_put_contents($directory.'/composer.json', json_encode([
        'repositories' => [['type' => 'artifact', 'url' => $directory.'/archives']],
    ], JSON_THROW_ON_ERROR));
    $rules = (string) file_get_contents(dirname(__DIR__, 3).'/tests/Consumer/lifecycle-rules.php');
    $process = new Process([
        PHP_BINARY, 'scripts/consumer-matrix-rows.php', '--assert-no-workspace-fallback', $directory, dirname(__DIR__, 3),
    ], dirname(__DIR__, 3));
    $process->run();

    try {
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
            ->and($rules)->not->toContain('packages/core')
            ->and($rules)->toContain('function consumerLifecycleEvaluate');
    } finally {
        (new Filesystem)->deleteDirectory($directory);
    }
    ConformanceProofControl::verify('tests/Unit/Testkit/ConsumerLifecycleHarnessTest.php::proves forum lifecycle tooling from the packed archive without a monorepo source fallback', 'consumer-lifecycle-fallback/v1', [
        'exit' => $process->getExitCode(),
        'error' => str_replace($directory, '<install>', $process->getErrorOutput()),
        'outcome' => $process->getExitCode() === 0 ? 'accepted' : 'rejected',
        'diagnostic' => $process->getExitCode() === 0 ? '' : str_replace($directory, '<install>', $process->getErrorOutput()),
    ], $this->dataName() === '' ? null : $this->dataName());
});

test('rejects a lifecycle install that falls back to workspace package sources', function (): void {
    $directory = sys_get_temp_dir().'/chatom-lifecycle-fallback-'.bin2hex(random_bytes(4));
    mkdir($directory);
    file_put_contents($directory.'/composer.json', json_encode([
        'repositories' => [['type' => 'path', 'url' => dirname(__DIR__, 3).'/packages/core']],
    ], JSON_THROW_ON_ERROR));
    $process = new Process([
        PHP_BINARY, 'scripts/consumer-matrix-rows.php', '--assert-no-workspace-fallback', $directory, dirname(__DIR__, 3),
    ], dirname(__DIR__, 3));
    $process->run();

    try {
        expect($process->getExitCode())->not->toBe(0)
            ->and($process->getErrorOutput())->toContain('refusing workspace source fallback');
    } finally {
        (new Filesystem)->deleteDirectory($directory);
    }
    ConformanceProofControl::verify('tests/Unit/Testkit/ConsumerLifecycleHarnessTest.php::rejects a lifecycle install that falls back to workspace package sources', 'consumer-lifecycle-fallback/v1', [
        'exit' => $process->getExitCode(),
        'error' => str_replace([$directory, dirname(__DIR__, 3)], ['<install>', '<repo>'], $process->getErrorOutput()),
        'outcome' => $process->getExitCode() === 0 ? 'accepted' : 'rejected',
        'diagnostic' => $process->getExitCode() === 0 ? '' : str_replace([$directory, dirname(__DIR__, 3)], ['<install>', '<repo>'], $process->getErrorOutput()),
    ], $this->dataName() === '' ? null : $this->dataName());
});

test('boots core with the forum archive absent and no forum class provider route or schema', function (): void {
    $result = consumerLifecycleEvaluate('core-only', lifecycleCoreObservation(), []);

    expect($result['ok'])->toBeTrue()
        ->and($result['lines'])->toContain('lifecycle: forum-source=unautoloadable')
        ->and($result['state']['core']['message_id'])->toBe('message-1');
    ConformanceProofControl::verify('tests/Unit/Testkit/ConsumerLifecycleHarnessTest.php::boots core with the forum archive absent and no forum class provider route or schema', 'consumer-lifecycle-evaluate/v1', [
        'problems' => $result['problems'],
        'lines' => $result['lines'],
        'core' => $result['state']['core'],
        'outcome' => $result['problems'] === [] ? 'accepted' : 'rejected',
        'diagnostic' => implode("\n", $result['problems']),
    ], $this->dataName() === '' ? null : $this->dataName());
});

test('installs archives from the artifact repository and refuses a workspace path', function (): void {
    $directory = sys_get_temp_dir().'/chatom-lifecycle-artifact-'.bin2hex(random_bytes(4));
    $clean = sys_get_temp_dir().'/chatom-lifecycle-artifact-clean-'.bin2hex(random_bytes(4));
    mkdir($directory);
    mkdir($clean);
    file_put_contents($clean.'/composer.json', json_encode([
        'repositories' => [['type' => 'artifact', 'url' => $clean.'/archives']],
    ], JSON_THROW_ON_ERROR));
    file_put_contents($directory.'/composer.json', json_encode([
        'repositories' => [
            ['type' => 'artifact', 'url' => $directory.'/archives'],
            ['type' => 'path', 'url' => '../../packages/forum'],
        ],
    ], JSON_THROW_ON_ERROR));
    $artifactOnly = new Process([
        PHP_BINARY, 'scripts/consumer-matrix-rows.php', '--assert-no-workspace-fallback', $clean, dirname(__DIR__, 3),
    ], dirname(__DIR__, 3));
    $artifactOnly->run();
    $process = new Process([
        PHP_BINARY, 'scripts/consumer-matrix-rows.php', '--assert-no-workspace-fallback', $directory, dirname(__DIR__, 3),
    ], dirname(__DIR__, 3));
    $process->run();
    $normalize = static fn (string $text): string => str_replace([$directory, $clean, dirname(__DIR__, 3)], ['<install>', '<install>', '<repo>'], $text);

    try {
        expect($artifactOnly->getExitCode())->toBe(0)
            ->and($artifactOnly->getErrorOutput())->toBe('')
            ->and($process->getExitCode())->not->toBe(0)
            ->and($process->getErrorOutput())->toContain('refusing workspace source fallback');
    } finally {
        (new Filesystem)->deleteDirectory($directory);
        (new Filesystem)->deleteDirectory($clean);
    }
    ConformanceProofControl::verify('tests/Unit/Testkit/ConsumerLifecycleHarnessTest.php::installs archives from the artifact repository and refuses a workspace path', 'consumer-lifecycle-fallback/v1', [
        'artifact_only_exit' => $artifactOnly->getExitCode(),
        'artifact_only_error' => $normalize($artifactOnly->getErrorOutput()),
        'workspace_path_exit' => $process->getExitCode(),
        'workspace_path_error' => $normalize($process->getErrorOutput()),
        'outcome' => $artifactOnly->getExitCode() === 0 && $process->getExitCode() !== 0 ? 'accepted' : 'rejected',
        'diagnostic' => $normalize($process->getErrorOutput()),
    ], $this->dataName() === '' ? null : $this->dataName());
});

test('keeps default-space core data while forum is installed disabled removed and reinstalled', function (): void {
    $proofObservations = [];
    $state = [];
    foreach (lifecycleSequenceObservations() as $stage => $observation) {
        $result = consumerLifecycleEvaluate($stage, $observation, $state);
        expect(ConformanceProofControl::observeFindings($result['problems'], $proofObservations, 'attempt-1'))->toBe([], $stage)
            ->and($result['ok'])->toBeTrue($stage)
            ->and($result['state']['core'])->toBe(consumerLifecycleCoreSnapshot(lifecycleCoreObservation()));
        $state = $result['state'];
    }
    ConformanceProofControl::verifyFindings('tests/Unit/Testkit/ConsumerLifecycleHarnessTest.php::keeps default-space core data while forum is installed disabled removed and reinstalled', 'owning-detector-findings/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

test('rejects a lifecycle record that loses default-space core data', function (): void {
    $proofObservations = [];
    $state = [];
    foreach (lifecycleSequenceObservations() as $stage => $observation) {
        if ($stage !== 'core-only') {
            $drifted = array_replace($observation, ['core_body_sha256' => hash('sha256', 'lost core data')]);
            $result = consumerLifecycleEvaluate($stage, $drifted, $state);
            expect($result['ok'])->toBeFalse($stage)
                ->and(ConformanceProofControl::observeFindings($result['problems'], $proofObservations, $stage))->toContain('default-space core body_sha256 changed');
        }
        $state = consumerLifecycleEvaluate($stage, $observation, $state)['state'];
    }
    ConformanceProofControl::verifyFindings('tests/Unit/Testkit/ConsumerLifecycleHarnessTest.php::rejects a lifecycle record that loses default-space core data', 'consumer-lifecycle-evaluate/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

test('reports a disabled forum plugin as unregistered from the graph while its rows stay', function (): void {
    $core = consumerLifecycleEvaluate('core-only', lifecycleCoreObservation(), []);
    $state = $core['state'];
    $state['forum_content'] = lifecycleForumContent();
    $result = consumerLifecycleEvaluate('disabled-retain', array_merge(lifecycleCoreObservation(), [
        'graph' => ['chatom.messages'],
        'forum_routes' => [],
        'topic_present' => true,
        'forum_schema_state' => 'unregistered',
        'forum_content' => lifecycleForumContent(),
    ]), $state);

    expect($result['ok'])->toBeTrue()
        ->and($result['lines'])->toContain('lifecycle: disabled contributions=unregistered data=retained schema-component=unregistered');
    ConformanceProofControl::verify('tests/Unit/Testkit/ConsumerLifecycleHarnessTest.php::reports a disabled forum plugin as unregistered from the graph while its rows stay', 'consumer-lifecycle-evaluate/v1', [
        'problems' => $result['problems'],
        'lines' => $result['lines'],
        'outcome' => $result['problems'] === [] ? 'accepted' : 'rejected',
        'diagnostic' => implode("\n", $result['problems']),
    ], $this->dataName() === '' ? null : $this->dataName());
});

test('rejects a disabled plugin whose physical rows were dropped', function (): void {
    $core = consumerLifecycleEvaluate('core-only', lifecycleCoreObservation(), []);
    $result = consumerLifecycleEvaluate('disabled-retain', array_merge(lifecycleCoreObservation(), [
        'graph' => [],
        'forum_routes' => [],
        'topic_present' => false,
        'forum_schema_state' => 'unregistered',
    ]), $core['state']);

    expect($result['ok'])->toBeFalse()
        ->and(implode("\n", $result['problems']))->toContain('disabling the plugin dropped forum rows');
    ConformanceProofControl::verifyFindings('tests/Unit/Testkit/ConsumerLifecycleHarnessTest.php::rejects a disabled plugin whose physical rows were dropped', 'consumer-lifecycle-evaluate/v1', ['disabled-retain' => $result['problems']], $this->dataName() === '' ? null : $this->dataName());
});

test('rejects a second journal row for a schema step on reinstall', function (): void {
    $core = consumerLifecycleEvaluate('core-only', lifecycleCoreObservation(), []);
    $installed = consumerLifecycleEvaluate('forum-installed', array_merge(lifecycleCoreObservation(), [
        'forum_class' => true,
        'topic_slug' => 'lifecycle-topic',
        'journal' => ['step-a'],
        'forum_core_channel_rows' => 1,
        'forum_content' => lifecycleForumContent(),
        'definitions_digest' => str_repeat('d', 64),
        'route_contract_sha256' => str_repeat('e', 64),
    ]), $core['state']);
    $result = consumerLifecycleEvaluate('reinstalled', array_merge(lifecycleCoreObservation(), [
        'topic_present' => true,
        'journal' => ['step-a', 'step-a'],
        'forum_content' => lifecycleForumContent(),
        'migrate_output' => 'Nothing to migrate.',
    ]), $installed['state']);

    expect($result['ok'])->toBeFalse()
        ->and(implode("\n", $result['problems']))->toContain('duplicate schema steps: step-a');
    ConformanceProofControl::verifyFindings('tests/Unit/Testkit/ConsumerLifecycleHarnessTest.php::rejects a second journal row for a schema step on reinstall', 'consumer-lifecycle-evaluate/v1', ['reinstalled' => $result['problems']], $this->dataName() === '' ? null : $this->dataName());
});

test('rejects a catalogue whose package hash is not the source archive', function (): void {
    $catalogue = lifecycleCatalogue();
    $catalogue['entries'][0]['package_sha256'] = str_repeat('0', 64);

    expect(fn () => consumerMinimumSelect($catalogue, ['^1.0'], str_repeat('ab', 32), '1.0.0'))
        ->toThrow(RuntimeException::class, 'catalogue package hash does not match the source archive');
});

test('rejects a candidate relabelled as an older version', function (): void {
    $catalogue = lifecycleCatalogue();
    $hash = chatomPackageSourceHash(dirname(__DIR__, 3).'/packages/core');
    $catalogue['entries'][0]['package_sha256'] = $hash;
    $catalogue['entries'][0]['version'] = '0.9.0';

    expect(fn () => consumerMinimumSelect($catalogue, ['^0.9'], $hash, '1.0.0'))
        ->toThrow(RuntimeException::class, 'candidate source relabelled as an older version');
});

test('rejects an unknown consumer resolution mode', function (): void {
    $process = lifecycleProcess('scripts/test-consumer-install.sh', 'consumer_resolution_mode nope');

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getErrorOutput())->toContain('unknown resolution mode: nope');
});

test('fails an incompatible core requirement before any boot', function (): void {
    expect(fn () => consumerMinimumSelect(lifecycleCatalogue(), ['^0.1.0'], lifecycleCatalogue()['entries'][0]['package_sha256'], '1.0.0'))
        ->toThrow(RuntimeException::class, 'incompatible core requirement');
});

test('refuses a lifecycle write outside the disposable sentinel', function (): void {
    $files = new Filesystem;
    $sentinel = sys_get_temp_dir().'/chatom-sentinel-'.bin2hex(random_bytes(4));
    $inside = $sentinel.'/app';
    $outside = sys_get_temp_dir().'/chatom-outside-'.bin2hex(random_bytes(4));
    $files->ensureDirectoryExists($inside);
    $files->ensureDirectoryExists($outside);
    file_put_contents($sentinel.'/.consumer-sentinel', "owned\n");

    try {
        $allowed = new Process(['bash', '-c', 'source scripts/test-consumer-install.sh; consumer_guard_write "$1" "$2/note"', 'guard', $sentinel, $inside], dirname(__DIR__, 3));
        $refused = new Process(['bash', '-c', 'source scripts/test-consumer-install.sh; consumer_guard_write "$1" "$2/note"', 'guard', $sentinel, $outside], dirname(__DIR__, 3));
        $allowed->run();
        $refused->run();

        expect($allowed->getExitCode())->toBe(0, $allowed->getErrorOutput())
            ->and($refused->getExitCode())->not->toBe(0)
            ->and($refused->getErrorOutput())->toContain('refusing to write outside the disposable sentinel');
    } finally {
        $files->deleteDirectory($sentinel);
        $files->deleteDirectory($outside);
    }
});

test('reports removed forum code as unregistered schema while the topic row stays', function (): void {
    $core = consumerLifecycleEvaluate('core-only', lifecycleCoreObservation(), []);
    $state = $core['state'];
    $state['topic_slug'] = 'lifecycle-topic';
    $state['forum_tables'] = ['forum' => ['chatom_forum_topics'], 'core' => ['chatom_forum_channels']];
    $state['forum_content'] = lifecycleForumContent();
    $kept = consumerLifecycleEvaluate('code-removed', array_merge(lifecycleCoreObservation(), [
        'forum_schema' => true,
        'forum_schema_state' => 'unregistered',
        'schema_warning' => 'SCHEMA_COMPONENT_UNREGISTERED package not registered; 1 tables kept',
        'topic_present' => true,
        'forum_content' => lifecycleForumContent(),
        'stale_route_cache' => 'chatom.forum.topics.store',
        'active_route_names' => ['chatom.channels.index'],
    ]), $state);
    $stillLoaded = consumerLifecycleEvaluate('code-removed', array_merge(lifecycleCoreObservation(), [
        'forum_class' => true,
        'forum_schema' => true,
        'forum_schema_state' => 'unregistered',
        'schema_warning' => 'package not registered',
        'topic_present' => true,
        'forum_content' => lifecycleForumContent(),
        'stale_route_cache' => 'chatom.forum.topics.store',
        'active_route_names' => ['chatom.channels.index'],
    ]), $state);

    expect($kept['ok'])->toBeTrue()
        ->and($stillLoaded['ok'])->toBeFalse()
        ->and(implode("\n", $stillLoaded['problems']))->toContain('forum class is autoloadable');
});

test('keeps removed forum routes out of the rebuilt route cache', function (): void {
    expect(consumerLifecycleActiveRoutes(['chatom.channels.index', 'chatom.messages.store']))->toBe([])
        ->and(implode(' ', consumerLifecycleActiveRoutes(['chatom.forum.topics.store'])))->toContain('rebuilt cache preserved removed forum routes');
});

test('refuses to uninstall a component while a dependent remains', function (): void {
    $core = consumerLifecycleEvaluate('core-only', lifecycleCoreObservation(), []);
    $state = $core['state'];
    $state['forum_space'] = 'forum';
    $state['forum_core_channel_rows'] = 1;
    $result = consumerLifecycleEvaluate('uninstall-component', array_merge(lifecycleCoreObservation(), [
        'dependent_uninstall_failed' => false,
        'dependent_registry_unchanged' => true,
        'registry' => [['space' => 'forum', 'component' => 'core', 'migration' => 'core-step']],
        'forum_owned_tables_present' => false,
        'forum_core_tables_present' => true,
        'forum_core_channel_rows' => 1,
    ]), $state);

    expect($result['ok'])->toBeFalse()
        ->and(implode("\n", $result['problems']))->toContain('uninstall of forum-space core was allowed while forum still depends on it');
});

test('keeps physical registry table names instead of prefixing them again', function (): void {
    $registry = [
        ['space' => 'forum', 'component' => 'core', 'tables' => ['chatom_forum_channels', 'chatom_forum_messages']],
        ['space' => 'forum', 'component' => 'forum', 'tables' => ['chatom_forum_topics', 'chatom_forum_topics']],
        ['space' => 'default', 'component' => 'core', 'tables' => ['chatom_channels']],
    ];
    $tables = consumerLifecyclePhysicalTables($registry, 'forum');

    expect($tables['core'])->toBe(['chatom_forum_channels', 'chatom_forum_messages'])
        ->and($tables['forum'])->toBe(['chatom_forum_topics'])
        ->and($tables['core'])->not->toContain('chatom_forum_chatom_forum_channels')
        ->and(implode(',', $tables['core']))->not->toContain('chatom_channels');

    $core = consumerLifecycleEvaluate('core-only', lifecycleCoreObservation(), []);
    $state = $core['state'];
    $state['forum_space'] = 'forum';
    $state['forum_core_channel_rows'] = 1;
    $installed = consumerLifecycleEvaluate('forum-installed', array_merge(lifecycleCoreObservation(), [
        'forum_class' => true,
        'topic_slug' => 'lifecycle-topic',
        'forum_space' => 'forum',
        'forum_tables' => $tables,
        'forum_core_channel_rows' => 1,
        'forum_content' => lifecycleForumContent(),
        'journal' => ['step-a'],
        'definitions_digest' => str_repeat('d', 64),
        'route_contract_sha256' => str_repeat('e', 64),
    ]), $state);

    expect($installed['ok'])->toBeTrue()
        ->and($installed['state']['forum_tables']['core'])->toBe(['chatom_forum_channels', 'chatom_forum_messages']);

    $missing = consumerLifecycleEvaluate('forum-installed', array_merge(lifecycleCoreObservation(), [
        'forum_class' => true,
        'topic_slug' => 'lifecycle-topic',
        'forum_core_channel_rows' => 0,
        'forum_tables' => $tables,
    ]), $core['state']);

    expect($missing['ok'])->toBeFalse()
        ->and(implode("\n", $missing['problems']))->toContain('forum space has no core channel row');
});

test('enables mysql trigger creators only on the owned disposable container', function (): void {
    $files = new Filesystem;
    $directory = sys_get_temp_dir().'/chatom-mysql-triggers-'.bin2hex(random_bytes(4));
    $files->ensureDirectoryExists($directory);
    $log = $directory.'/docker.log';
    $stub = $directory.'/docker';
    $sentinel = $directory.'/sentinel';
    file_put_contents($sentinel, "owned\n");
    file_put_contents($stub, "#!/bin/sh\nprintf '%s\n' \"$*\" >> ".escapeshellarg($log)."\n");
    chmod($stub, 0755);
    $command = 'export CONSUMER_DB_DOCKER_BIN='.escapeshellarg($stub)
        .' CONSUMER_DB_CONTAINER=owned-mysql CONSUMER_DB_NETWORK=owned-net CONSUMER_DB_SENTINEL='.escapeshellarg($sentinel)
        .'; consumer_db_enable_mysql_triggers owned-mysql secret-not-logged; consumer_db_cleanup';
    $process = lifecycleProcess('scripts/test-consumer-db.sh', $command);
    $script = (string) file_get_contents(dirname(__DIR__, 3).'/scripts/test-consumer-db.sh');

    try {
        $recorded = is_file($log) ? (string) file_get_contents($log) : '';
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
            ->and($recorded)->toContain('exec owned-mysql mysql -uroot')
            ->and($recorded)->toContain('SET GLOBAL log_bin_trust_function_creators = 1')
            ->and($recorded)->toContain('rm -f owned-mysql')
            ->and($recorded)->not->toContain('foreign-container')
            ->and(is_file($sentinel))->toBeFalse()
            ->and(substr_count($script, 'consumer_db_enable_mysql_triggers'))->toBe(2);
        $pgsql = substr($script, (int) strpos($script, 'if [[ "$engine" == "pgsql" ]]; then'), 400);
        expect($pgsql)->not->toContain('consumer_db_enable_mysql_triggers');
    } finally {
        $files->deleteDirectory($directory);
    }
});

test('separates forum-space core tables from forum-owned tables', function (): void {
    $core = consumerLifecycleEvaluate('core-only', lifecycleCoreObservation(), []);
    $state = $core['state'];
    $state['forum_space'] = 'forum';
    $state['forum_core_channel_rows'] = 2;
    $state['forum_content'] = lifecycleForumContent();
    $kept = consumerLifecycleEvaluate('uninstall-component', array_merge(lifecycleCoreObservation(), [
        'dependent_uninstall_failed' => true,
        'dependent_registry_unchanged' => true,
        'registry' => [['space' => 'forum', 'component' => 'core', 'migration' => 'core-step']],
        'forum_owned_tables_present' => false,
        'forum_core_tables_present' => true,
        'forum_core_channel_rows' => 2,
        'forum_content' => lifecycleForumContent(),
    ]), $state);
    $state['forum_core_channel_rows'] = 2;
    $erased = consumerLifecycleEvaluate('uninstall-component', array_merge(lifecycleCoreObservation(), [
        'dependent_uninstall_failed' => true,
        'dependent_registry_unchanged' => true,
        'registry' => [],
        'forum_owned_tables_present' => false,
        'forum_core_tables_present' => false,
        'forum_core_channel_rows' => 0,
    ]), $state);

    expect($kept['ok'])->toBeTrue()
        ->and($erased['ok'])->toBeFalse()
        ->and(implode("\n", $erased['problems']))->toContain('forum-space core tables were removed');
});

test('wires an isolated loopback port and refuses a non-test database', function (): void {
    expect(consumerDbHostPort('[{"HostIp":"127.0.0.1","HostPort":"54321"}]'))->toBe('54321');
    expect(fn () => consumerDbHostPort('[{"HostIp":"0.0.0.0","HostPort":"54321"}]'))
        ->toThrow(RuntimeException::class, 'non-loopback port binding');
    $process = lifecycleProcess('scripts/test-consumer-db.sh', 'DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=1 DB_DATABASE=chatom consumer_db_require_connection mysql');

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getErrorOutput())->toContain('refusing non-test database');
    ConformanceProofControl::verify('tests/Unit/Testkit/ConsumerLifecycleHarnessTest.php::wires an isolated loopback port and refuses a non-test database', 'consumer-db-isolation/v1', ['loopback_port' => consumerDbHostPort('[{"HostIp":"127.0.0.1","HostPort":"54321"}]'), 'unsafe_database_exit' => $process->getExitCode(), 'diagnostic' => trim($process->getErrorOutput()), 'outcome' => 'accepted']);
});

test('times out when the isolated database never becomes ready', function (): void {
    $probe = sys_get_temp_dir().'/chatom-db-probe-'.bin2hex(random_bytes(4));
    file_put_contents($probe, "#!/bin/sh\nexit 1\n");
    chmod($probe, 0755);
    $process = lifecycleProcess(
        'scripts/test-consumer-db.sh',
        'CONSUMER_DB_READY_ATTEMPTS=2 CONSUMER_DB_READY_SLEEP=0 CONSUMER_DB_READY_PROBE='.escapeshellarg($probe).' consumer_db_wait_ready',
    );

    try {
        expect($process->getExitCode())->not->toBe(0)
            ->and($process->getErrorOutput())->toContain('isolated database was not ready');
    } finally {
        unlink($probe);
    }
});

test('waits for authenticated readiness but refuses exhausted attempts', function (): void {
    $directory = sys_get_temp_dir().'/chatom-db-auth-wait-'.bin2hex(random_bytes(4));
    $files = new Filesystem;
    $files->ensureDirectoryExists($directory);
    $probe = $directory.'/probe';
    file_put_contents($probe, <<<'SH'
#!/bin/sh
count=0
[ ! -f "$CHATOM_AUTH_COUNT" ] || count=$(cat "$CHATOM_AUTH_COUNT")
count=$((count + 1))
printf '%s' "$count" > "$CHATOM_AUTH_COUNT"
[ "$count" -ge "${CHATOM_AUTH_SUCCESS_AT:-99}" ]
SH);
    chmod($probe, 0755);

    try {
        $environment = 'CONSUMER_DB_AUTH_ATTEMPTS=3 CONSUMER_DB_AUTH_SLEEP=0 CONSUMER_DB_AUTH_PROBE='.escapeshellarg($probe).' CHATOM_AUTH_COUNT='.escapeshellarg($directory.'/count');
        $eventual = lifecycleProcess('scripts/test-consumer-db.sh', $environment.' CHATOM_AUTH_SUCCESS_AT=2 consumer_db_wait_auth');
        expect($eventual->getExitCode())->toBe(0)->and(file_get_contents($directory.'/count'))->toBe('2');
        unlink($directory.'/count');
        $failed = lifecycleProcess('scripts/test-consumer-db.sh', $environment.' consumer_db_wait_auth');
        expect($failed->getExitCode())->not->toBe(0)
            ->and(file_get_contents($directory.'/count'))->toBe('3')
            ->and($failed->getErrorOutput())->toContain('authentication failed after 3 attempts');
    } finally {
        $files->deleteDirectory($directory);
    }
});

test('fails closed when database authentication fails and does not fall back', function (): void {
    $probe = sys_get_temp_dir().'/chatom-db-auth-'.bin2hex(random_bytes(4));
    file_put_contents($probe, "#!/bin/sh\necho auth-failed >&2\nexit 1\n");
    chmod($probe, 0755);
    $script = <<<'BASH'
DB_CONNECTION=sqlite
CONSUMER_DB_AUTH_PROBE=%s
if consumer_db_assert_auth; then
  echo fallback
else
  printf 'DB_CONNECTION=%%s\n' "$DB_CONNECTION"
fi
BASH;
    $process = lifecycleProcess('scripts/test-consumer-db.sh', sprintf($script, escapeshellarg($probe)));

    try {
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
            ->and($process->getOutput())->toContain('DB_CONNECTION=sqlite')
            ->and($process->getOutput())->not->toContain('fallback')
            ->and($process->getErrorOutput())->toContain('auth-failed');
    } finally {
        unlink($probe);
    }
});

test('removes only the owned container network and sentinel on cleanup', function (): void {
    $files = new Filesystem;
    $directory = sys_get_temp_dir().'/chatom-db-cleanup-'.bin2hex(random_bytes(4));
    $files->ensureDirectoryExists($directory);
    $log = $directory.'/docker.log';
    $stub = $directory.'/docker';
    $sentinel = $directory.'/sentinel';
    file_put_contents($sentinel, "owned\n");
    file_put_contents($stub, "#!/bin/sh\nprintf '%s\n' \"$*\" >> ".escapeshellarg($log)."\n");
    chmod($stub, 0755);
    $command = 'export CONSUMER_DB_DOCKER_BIN='.escapeshellarg($stub)
        .' CONSUMER_DB_CONTAINER=owned-container CONSUMER_DB_NETWORK=owned-net CONSUMER_DB_SENTINEL='.escapeshellarg($sentinel)
        .'; consumer_db_arm_trap; kill -TERM $$';
    $process = lifecycleProcess('scripts/test-consumer-db.sh', $command);

    try {
        $recorded = is_file($log) ? (string) file_get_contents($log) : '';
        expect($process->getExitCode())->toBe(143)
            ->and($recorded)->toContain('rm -f owned-container')
            ->and($recorded)->toContain('network rm owned-net')
            ->and($recorded)->not->toContain('foreign-container')
            ->and(is_file($sentinel))->toBeFalse();
    } finally {
        $files->deleteDirectory($directory);
    }
});

test('loads lifecycle actors only after the consumer autoload', function (): void {
    $root = dirname(__DIR__, 3);
    $source = (string) file_get_contents($root.'/tests/Consumer/lifecycle.php');
    $install = (string) file_get_contents($root.'/scripts/test-consumer-install.sh');
    $process = new Process([PHP_BINARY, $root.'/tests/Consumer/lifecycle.php', 'core-only'], '/tmp');
    $process->run();

    expect($source)->not->toContain('class LifecycleActor')
        ->and(strpos($source, 'require $autoload'))->toBeLessThan(strpos($source, 'lifecycle-actors.php'))
        ->and($install)->toContain('lifecycle-actors.php')
        ->and($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('missing vendor/autoload.php')
        ->and($process->getErrorOutput())->not->toContain('Actor" not found');
});

test('keeps a consumer receipt byte-stable when only the clock and boot sample change', function (): void {
    $root = dirname(__DIR__, 3);
    $files = new Filesystem;
    $directory = sys_get_temp_dir().'/chatom-receipt-'.bin2hex(random_bytes(4));
    $files->ensureDirectoryExists($directory.'/app');
    $files->ensureDirectoryExists($directory.'/artifacts');
    $files->ensureDirectoryExists($directory.'/receipts');
    file_put_contents($directory.'/row.json', json_encode([
        'id' => 'cell-idempotent',
        'baseline' => 'B-SUPPORT-laravel-13',
        'profile' => 'core-only',
        'resolution_mode' => 'lowest',
        'expect' => 'green',
    ], JSON_THROW_ON_ERROR));
    file_put_contents($directory.'/app/smoke-uncached.txt', "core: send=ok\n");
    file_put_contents($directory.'/app/runtime.json', '{"no_dev":true}');
    file_put_contents($directory.'/app/package-budgets.json', json_encode([
        'boot_ms' => 10.5, 'memory_bytes' => 100, 'verdict' => 'OBSERVED',
    ], JSON_THROW_ON_ERROR));
    $command = [
        PHP_BINARY, $root.'/scripts/consumer-receipt.php',
        $directory.'/row.json', $directory.'/app', 'green', $directory.'/artifacts', $directory.'/receipts',
    ];
    $path = $directory.'/receipts/cell-idempotent.json';

    try {
        $first = new Process($command, $root);
        $first->mustRun();
        $bytes = (string) file_get_contents($path);
        sleep(1);
        file_put_contents($directory.'/app/package-budgets.json', json_encode([
            'boot_ms' => 99.25, 'memory_bytes' => 999, 'verdict' => 'OBSERVED',
        ], JSON_THROW_ON_ERROR));
        $second = new Process($command, $root);
        $second->mustRun();
        expect($second->getOutput())->toContain('unchanged')
            ->and(file_get_contents($path))->toBe($bytes)
            ->and($bytes)->toContain('"boot_ms": 10.5');

        file_put_contents($directory.'/app/smoke-uncached.txt', "core: send=ok\ndoctor: errors=0\n");
        $third = new Process($command, $root);
        $third->mustRun();
        expect(file_get_contents($path))->not->toBe($bytes)
            ->and((string) file_get_contents($path))->toContain('doctor: errors=0');
    } finally {
        $files->deleteDirectory($directory);
    }
});

test('record_runtime records runtime evidence from the two arguments callers pass', function (): void {
    $files = new Filesystem;
    $directory = sys_get_temp_dir().'/chatom-runtime-'.bin2hex(random_bytes(4));
    $app = $directory.'/app';
    $files->ensureDirectoryExists($app.'/vendor/composer');
    $files->ensureDirectoryExists($directory.'/bin');
    file_put_contents($app.'/vendor/composer/installed.json', json_encode([
        'packages' => [],
        'dev' => false,
        'dev-package-names' => [],
    ], JSON_THROW_ON_ERROR));
    file_put_contents($app.'/vendor/composer/autoload_real.php', "<?php\n\$loader->setClassMapAuthoritative(true);\n");
    file_put_contents($directory.'/bin/composer', <<<'SH'
#!/bin/sh
if [ "$1" = "why" ] && [ "$2" = "ext-fileinfo" ]; then
  printf '%s\n' 'laravel/framework requires ext-fileinfo'
fi
exit 0
SH);
    chmod($directory.'/bin/composer', 0755);
    $command = 'export PATH='.escapeshellarg($directory.'/bin').':$PATH; record_runtime '.escapeshellarg($app).' host';

    try {
        $process = lifecycleProcess('scripts/test-consumer-install.sh', $command);
        $runtime = json_decode((string) file_get_contents($app.'/runtime.json'), true, flags: JSON_THROW_ON_ERROR);

        expect($process->getExitCode())->toBe(0, $process->getErrorOutput().$process->getOutput())
            ->and($process->getErrorOutput())->not->toContain('Undefined array key')
            ->and($process->getOutput())->toContain('runtime: host no-dev optional-dependencies-not-required-by-chatom')
            ->and($runtime['runtime'])->toBe('host')
            ->and($runtime['no_dev'])->toBeTrue()
            ->and($runtime['classmap_authoritative'])->toBeTrue()
            ->and($runtime['optional_dependencies'])->toBe([
                'ext-curl' => [],
                'ext-fileinfo' => ['laravel/framework'],
                'ext-redis' => [],
                'symfony/process' => [],
                'predis/predis' => [],
            ])
            ->and($runtime['php_modules'])->toContain('core')
            ->and($runtime['php'])->not->toBe('');
    } finally {
        $files->deleteDirectory($directory);
    }
});

function lifecycleMemory(): Capsule
{
    $capsule = new Capsule;
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
    $capsule->setAsGlobal();
    $capsule->bootEloquent();

    return $capsule;
}

function lifecycleMemoryApp(Capsule $capsule): object
{
    return new class($capsule)
    {
        public function __construct(private Capsule $capsule) {}

        public function make(string $abstract): Capsule
        {
            unset($abstract);

            return $this->capsule;
        }
    };
}

test('refuses a server database that has no ownership sentinel before installation', function (): void {
    $root = dirname(__DIR__, 3);
    $install = (string) file_get_contents($root.'/scripts/test-consumer-install.sh');
    $start = strpos($install, 'install_forum_lifecycle()');
    $body = substr($install, (int) $start, strpos($install, "\nrun_row()") - (int) $start);
    $process = new Process([
        'env', '-u', 'CONSUMER_DB_SENTINEL', '-u', 'CONSUMER_DB_CONTAINER', '-u', 'CONSUMER_DB_NETWORK',
        'CONSUMER_DB_WRAPPER=1', 'DB_CONNECTION=mysql', 'DB_HOST=127.0.0.1', 'DB_PORT=3306', 'DB_DATABASE=shared_test',
        'bash', 'scripts/test-consumer-db.sh', '--check-identity', 'mysql',
    ], $root);

    $process->run();

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getErrorOutput())->toContain('refusing database without an ownership sentinel')
        ->and(strpos($body, 'require_isolated_database'))->toBeLessThan(strpos($body, 'composer create-project'));
});

test('refuses a database whose ownership sentinel or container inspect does not match', function (): void {
    $directory = sys_get_temp_dir().'/chatom-db-own-'.bin2hex(random_bytes(4));
    mkdir($directory);
    $sentinel = $directory.'/sentinel';
    file_put_contents($sentinel, "container=owned-mysql\nnetwork=owned-net\nengine=mysql\nhost=127.0.0.1\nport=33061\ndatabase=owned_test\nlabel=chatom.consumer-db=1\n");
    $mismatch = lifecycleProcess('scripts/test-consumer-db.sh', 'CONSUMER_DB_SENTINEL='.escapeshellarg($sentinel).' CONSUMER_DB_CONTAINER=owned-mysql CONSUMER_DB_NETWORK=owned-net DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=33061 DB_DATABASE=shared_test consumer_db_require_connection mysql');
    $inspect = $directory.'/inspect.json';
    file_put_contents($inspect, json_encode([[
        'Name' => '/owned-mysql',
        'Config' => ['Labels' => ['chatom.consumer-db' => '1'], 'Env' => ['MYSQL_DATABASE=owned_test']],
        'NetworkSettings' => [
            'Ports' => ['3306/tcp' => [['HostIp' => '127.0.0.1', 'HostPort' => '1']]],
            'Networks' => ['owned-net' => ['NetworkID' => 'owned']],
        ],
    ]], JSON_THROW_ON_ERROR));
    $stub = $directory.'/docker';
    file_put_contents($stub, "#!/bin/sh\nif [ \"\$1\" = inspect ]; then cat \"\$CONSUMER_DB_INSPECT_FILE\"; exit 0; fi\nexit 1\n");
    chmod($stub, 0755);
    $port = lifecycleProcess('scripts/test-consumer-db.sh', 'CONSUMER_DB_DOCKER_BIN='.escapeshellarg($stub).' CONSUMER_DB_INSPECT_FILE='.escapeshellarg($inspect).' CONSUMER_DB_SENTINEL='.escapeshellarg($sentinel).' CONSUMER_DB_CONTAINER=owned-mysql CONSUMER_DB_NETWORK=owned-net DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=33061 DB_DATABASE=owned_test consumer_db_require_connection mysql');

    try {
        expect($mismatch->getExitCode())->not->toBe(0)
            ->and($mismatch->getErrorOutput())->toContain('refusing database ownership mismatch')
            ->and($port->getExitCode())->not->toBe(0)
            ->and($port->getErrorOutput())->toContain('refusing database port mismatch');
    } finally {
        (new Filesystem)->deleteDirectory($directory);
    }
});

test('accepts a loopback database bound to the wrapper container', function (): void {
    $directory = sys_get_temp_dir().'/chatom-db-bound-'.bin2hex(random_bytes(4));
    mkdir($directory);
    $sentinel = $directory.'/sentinel';
    file_put_contents($sentinel, "container=owned-mysql\nnetwork=owned-net\nengine=mysql\nhost=127.0.0.1\nport=33061\ndatabase=owned_test\nlabel=chatom.consumer-db=1\n");
    $inspect = $directory.'/inspect.json';
    file_put_contents($inspect, json_encode([[
        'Name' => '/owned-mysql',
        'Config' => ['Labels' => ['chatom.consumer-db' => '1'], 'Env' => ['MYSQL_DATABASE=owned_test', 'MYSQL_PASSWORD=not-logged']],
        'NetworkSettings' => [
            'Ports' => ['3306/tcp' => [['HostIp' => '127.0.0.1', 'HostPort' => '33061']]],
            'Networks' => ['owned-net' => ['NetworkID' => 'owned']],
        ],
    ]], JSON_THROW_ON_ERROR));
    $stub = $directory.'/docker';
    file_put_contents($stub, "#!/bin/sh\nif [ \"\$1\" = inspect ]; then cat \"\$CONSUMER_DB_INSPECT_FILE\"; exit 0; fi\nexit 1\n");
    chmod($stub, 0755);
    $process = lifecycleProcess('scripts/test-consumer-db.sh', 'CONSUMER_DB_DOCKER_BIN='.escapeshellarg($stub).' CONSUMER_DB_INSPECT_FILE='.escapeshellarg($inspect).' CONSUMER_DB_SENTINEL='.escapeshellarg($sentinel).' CONSUMER_DB_CONTAINER=owned-mysql CONSUMER_DB_NETWORK=owned-net DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=33061 DB_DATABASE=owned_test consumer_db_require_connection mysql');

    try {
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput().$process->getOutput())
            ->and($process->getOutput())->not->toContain('not-logged');
    } finally {
        (new Filesystem)->deleteDirectory($directory);
    }
});

test('reads migration multiplicity from the migrations table on reinstall', function (): void {
    require_once dirname(__DIR__, 3).'/tests/Consumer/lifecycle.php';
    $capsule = lifecycleMemory();
    $schema = $capsule->schema();
    $schema->create('migrations', function (Blueprint $table): void {
        $table->increments('id');
        $table->string('migration');
        $table->integer('batch');
    });
    $capsule->table('migrations')->insert([
        ['migration' => 'create_categories', 'batch' => 1],
    ]);
    $baseline = lifecycleMigrationJournal($capsule->connection());
    $core = consumerLifecycleEvaluate('core-only', lifecycleCoreObservation(), []);
    $installed = consumerLifecycleEvaluate('forum-installed', array_merge(lifecycleCoreObservation(), [
        'forum_class' => true,
        'topic_slug' => 'lifecycle-topic',
        'forum_core_channel_rows' => 1,
        'forum_content' => lifecycleForumContent(),
        'journal' => $baseline,
    ]), $core['state']);
    $capsule->table('migrations')->insert([
        ['migration' => 'create_categories', 'batch' => 2],
    ]);
    $duplicated = lifecycleMigrationJournal($capsule->connection());
    $again = consumerLifecycleEvaluate('reinstalled', array_merge(lifecycleCoreObservation(), [
        'topic_present' => true,
        'forum_content' => lifecycleForumContent(),
        'journal' => $duplicated,
        'migrate_output' => 'Nothing to migrate.',
    ]), $installed['state']);
    $clean = consumerLifecycleEvaluate('reinstalled', array_merge(lifecycleCoreObservation(), [
        'topic_present' => true,
        'forum_content' => lifecycleForumContent(),
        'journal' => $baseline,
        'migrate_output' => 'Nothing to migrate.',
    ]), $installed['state']);

    expect($baseline)->toBe(['create_categories'])
        ->and($duplicated)->toBe(['create_categories', 'create_categories'])
        ->and($again['ok'])->toBeFalse()
        ->and(implode("\n", $again['problems']))->toContain('duplicate schema steps: create_categories')
        ->and($clean['ok'])->toBeTrue();
});

test('fails retention when the observer sees a deleted or corrupted first post and keeps forum-space core data', function (): void {
    require_once dirname(__DIR__, 3).'/tests/Consumer/lifecycle.php';
    $capsule = lifecycleMemory();
    $schema = $capsule->schema();
    $schema->create('chatom_forum_topics', function (Blueprint $table): void {
        $table->string('channel_id');
        $table->string('slug');
        $table->string('first_message_id')->nullable();
    });
    $schema->create('chatom_forum_messages', function (Blueprint $table): void {
        $table->string('id');
        $table->string('channel_id');
        $table->text('body')->nullable();
    });
    $schema->create('chatom_forum_channels', function (Blueprint $table): void {
        $table->string('id');
    });
    $capsule->table('chatom_forum_channels')->insert(['id' => 'forum-channel-1']);
    $capsule->table('chatom_forum_messages')->insert([
        'id' => 'forum-message-1', 'channel_id' => 'forum-channel-1', 'body' => 'first post',
    ]);
    $capsule->table('chatom_forum_topics')->insert([
        'channel_id' => 'forum-channel-1', 'slug' => 'lifecycle-topic', 'first_message_id' => 'forum-message-1',
    ]);
    $tables = ['forum' => ['chatom_forum_topics'], 'core' => ['chatom_forum_channels', 'chatom_forum_messages']];
    $app = lifecycleMemoryApp($capsule);
    $seen = lifecycleObserveForumContent($app, ['topic_slug' => 'lifecycle-topic', 'forum_tables' => $tables]);
    $core = consumerLifecycleEvaluate('core-only', lifecycleCoreObservation(), []);
    $state = $core['state'];
    $state['forum_content'] = $seen;
    $state['forum_space'] = 'forum';
    $state['forum_core_channel_rows'] = 1;
    $capsule->table('chatom_forum_messages')->where('id', 'forum-message-1')->delete();
    $capsule->table('chatom_forum_topics')->where('slug', 'lifecycle-topic')->update(['first_message_id' => null]);
    $deleted = lifecycleObserveForumContent($app, [
        'topic_slug' => 'lifecycle-topic', 'forum_tables' => $tables, 'forum_content' => $seen,
    ]);
    $lost = consumerLifecycleEvaluate('disabled-retain', array_merge(lifecycleCoreObservation(), [
        'graph' => [], 'forum_routes' => [], 'forum_schema_state' => 'unregistered',
        'topic_present' => $deleted['topic_slug'] !== '' && $deleted['first_message_id'] !== '' && $deleted['first_post_sha256'] !== '',
        'forum_content' => $deleted,
    ]), $state);
    $capsule->table('chatom_forum_messages')->insert([
        'id' => 'forum-message-1', 'channel_id' => 'forum-channel-1', 'body' => 'tampered',
    ]);
    $capsule->table('chatom_forum_topics')->where('slug', 'lifecycle-topic')->update(['first_message_id' => 'forum-message-1']);
    $corrupted = lifecycleObserveForumContent($app, ['topic_slug' => 'lifecycle-topic', 'forum_tables' => $tables]);
    $tampered = consumerLifecycleEvaluate('code-removed', array_merge(lifecycleCoreObservation(), [
        'forum_schema' => true,
        'forum_schema_state' => 'unregistered',
        'schema_warning' => 'SCHEMA_COMPONENT_UNREGISTERED package not registered',
        'topic_present' => true,
        'forum_content' => $corrupted,
        'stale_route_cache' => 'chatom.forum.topics.store',
        'active_route_names' => ['chatom.channels.index'],
    ]), $state);
    $schema->drop('chatom_forum_topics');
    $capsule->table('chatom_forum_messages')->where('id', 'forum-message-1')->update(['body' => 'first post']);
    $keptCore = lifecycleObserveForumContent($app, [
        'topic_slug' => 'lifecycle-topic', 'forum_tables' => $tables, 'forum_content' => $seen,
    ]);
    $uninstalled = consumerLifecycleEvaluate('uninstall-component', array_merge(lifecycleCoreObservation(), [
        'dependent_uninstall_failed' => true,
        'dependent_registry_unchanged' => true,
        'registry' => [['space' => 'forum', 'component' => 'core', 'migration' => 'core-step']],
        'forum_owned_tables_present' => false,
        'forum_core_tables_present' => true,
        'forum_core_channel_rows' => 1,
        'forum_content' => $keptCore,
    ]), $state);

    expect($seen['first_message_id'])->toBe('forum-message-1')
        ->and($seen['first_post_sha256'])->toBe(hash('sha256', 'first post'))
        ->and($lost['ok'])->toBeFalse()
        ->and(implode("\n", $lost['problems']))->toContain('retained forum first_message_id changed')
        ->and($tampered['ok'])->toBeFalse()
        ->and(implode("\n", $tampered['problems']))->toContain('retained forum first_post_sha256 changed')
        ->and($uninstalled['ok'])->toBeTrue()
        ->and($keptCore['forum_message_sha256'])->toBe(hash('sha256', 'first post'))
        ->and($keptCore['topic_slug'])->toBe('');
});

test('keeps installed retained reinstalled and uninstalled receipt evidence apart', function (): void {
    require_once dirname(__DIR__, 3).'/tests/Consumer/lifecycle.php';
    require_once dirname(__DIR__, 3).'/scripts/consumer-receipt.php';
    $files = new Filesystem;
    $directory = sys_get_temp_dir().'/chatom-lifecycle-report-'.bin2hex(random_bytes(4));
    $files->ensureDirectoryExists($directory);
    $previous = getcwd();
    chdir($directory);

    try {
        $stages = [
            'forum-installed' => [['migration' => 'installed']],
            'cache-parity' => [['migration' => 'cache']],
            'cache-parity-cleared' => [['migration' => 'cache-cleared']],
            'disabled-retain' => [['migration' => 'retained']],
            'code-removed' => [['migration' => 'unregistered']],
            'reinstalled' => [['migration' => 'reinstalled']],
            'uninstall-component' => [['migration' => 'uninstalled']],
        ];

        foreach ($stages as $stage => $registry) {
            lifecycleRecordStage($stage, [
                'registry' => $registry,
                'status' => [['state' => $stage]],
                'journal' => $stage === 'reinstalled' ? ['create_categories', 'create_categories'] : ['create_categories'],
                'definitions_digest' => str_repeat('a', 64),
                'core_body_sha256' => str_repeat('b', 64),
                'forum_content' => ['first_post_sha256' => str_repeat('c', 64)],
            ], ['ok' => true, 'problems' => [], 'state' => ['stage' => $stage], 'lines' => []]);
            lifecycleAppendCommand($stage, 'php lifecycle.php '.$stage, 0);
        }

        $report = json_decode((string) file_get_contents($directory.'/lifecycle-report.json'), true, flags: JSON_THROW_ON_ERROR);
        $incomplete = $report;
        unset($incomplete['commands'][0]['exit']);

        expect($report['stage_evidence']['forum-installed']['registry'])->toBe([['migration' => 'installed']])
            ->and($report['stage_evidence']['disabled-retain']['registry'])->toBe([['migration' => 'retained']])
            ->and($report['stage_evidence']['code-removed']['registry'])->toBe([['migration' => 'unregistered']])
            ->and($report['stage_evidence']['reinstalled']['registry'])->toBe([['migration' => 'reinstalled']])
            ->and($report['stage_evidence']['reinstalled']['journal'])->toBe(['create_categories', 'create_categories'])
            ->and($report['stage_evidence']['uninstall-component']['registry'])->toBe([['migration' => 'uninstalled']])
            ->and($report['commands'])->toHaveCount(7)
            ->and(consumerLifecycleReceiptProblems($report))->toBe([])
            ->and(consumerLifecycleReceiptProblems($incomplete))->toContain('incomplete command evidence');
    } finally {
        chdir($previous);
        $files->deleteDirectory($directory);
    }
});

function lifecycleProofReceipt(array $overrides = []): array
{
    $coreDigest = str_repeat('a', 64);
    $forumDigest = str_repeat('b', 64);
    $disabledDigest = str_repeat('c', 64);
    $message = '01a18314-1476-729a-a9ab-a58bf5ebab9f';
    $channel = '01a18314-1457-717e-9a5e-08e3921e071a';
    $slug = 'lifecycle-topic-178d3ffc';
    $content = [
        'topic_slug' => $slug,
        'topic_channel_id' => $channel,
        'first_message_id' => $message,
        'first_post_sha256' => str_repeat('d', 64),
        'forum_channel_id' => $channel,
        'forum_message_id' => $message,
        'forum_message_sha256' => str_repeat('d', 64),
    ];
    $kept = $content;
    $kept['topic_slug'] = '';
    $kept['topic_channel_id'] = '';
    $kept['first_message_id'] = '';
    $kept['first_post_sha256'] = '';
    $stage = static function (string $digest, array $forum) use ($coreDigest): array {
        return [
            'registry' => [['migration' => 'create_topics']],
            'status' => [['state' => 'up']],
            'journal' => ['create_topics'],
            'digests' => ['definitions' => $digest, 'core_body_sha256' => $coreDigest],
            'forum_content' => $forum,
            'identities' => ['source' => ['source_sha' => str_repeat('e', 40)]],
        ];
    };
    $receipt = [
        'observed_at' => '2026-10-28T15:16:07+00:00',
        'php_cli' => '8.4.27',
        'package_budgets' => ['boot_ms' => 10.5, 'memory_bytes' => 100, 'verdict' => 'OBSERVED'],
        'lifecycle' => [
            'commands' => [[
                'stage' => 'core-only',
                'name' => 'record_runtime /tmp/var/consumer-work/cell-php84-l13-sqlite-forum-lifecycle.hIfRpP host',
                'exit' => 0,
            ]],
            'stage_evidence' => [
                'core-only' => $stage($coreDigest, ['topic_slug' => '', 'first_message_id' => '', 'forum_message_id' => '']),
                'forum-installed' => $stage($forumDigest, $content),
                'cache-parity' => $stage($forumDigest, $content),
                'disabled-retain' => $stage($disabledDigest, $content),
                'reinstalled' => $stage($forumDigest, $content),
                'uninstall-component' => $stage($forumDigest, $kept),
            ],
        ],
    ];

    return array_replace_recursive($receipt, $overrides);
}

test('treats a second lifecycle receipt with new ids and the same relationships as the same proof', function (): void {
    require_once dirname(__DIR__, 3).'/scripts/consumer-receipt.php';
    $first = lifecycleProofReceipt();
    $second = lifecycleProofReceipt([
        'observed_at' => '2026-10-28T18:00:00+00:00',
        'package_budgets' => ['boot_ms' => 99, 'memory_bytes' => 5],
    ]);
    $second['lifecycle']['commands'][0]['name'] = 'record_runtime /tmp/var/consumer-work/cell-php84-l13-sqlite-forum-lifecycle.k3R4xy host';
    $otherMessage = '01a18320-adbc-7134-ad38-2cd5e541cd50';
    $otherChannel = '01a18320-adb1-73c1-8efa-6292fd87b0ab';
    $otherSlug = 'lifecycle-topic-e13e132f';

    foreach (['forum-installed', 'cache-parity', 'disabled-retain', 'reinstalled'] as $stage) {
        $content = $second['lifecycle']['stage_evidence'][$stage]['forum_content'];
        $content['topic_slug'] = $otherSlug;
        $content['topic_channel_id'] = $otherChannel;
        $content['first_message_id'] = $otherMessage;
        $content['forum_channel_id'] = $otherChannel;
        $content['forum_message_id'] = $otherMessage;
        $second['lifecycle']['stage_evidence'][$stage]['forum_content'] = $content;
    }
    $kept = $second['lifecycle']['stage_evidence']['uninstall-component']['forum_content'];
    $kept['forum_channel_id'] = $otherChannel;
    $kept['forum_message_id'] = $otherMessage;
    $second['lifecycle']['stage_evidence']['uninstall-component']['forum_content'] = $kept;

    expect(consumerReceiptProof($first))->toBe(consumerReceiptProof($second));
});

test('rejects a lifecycle proof whose retained message id or definition grouping changed', function (): void {
    require_once dirname(__DIR__, 3).'/scripts/consumer-receipt.php';
    $base = consumerReceiptProof(lifecycleProofReceipt());
    $splitMessage = lifecycleProofReceipt();
    $splitMessage['lifecycle']['stage_evidence']['reinstalled']['forum_content']['first_message_id'] = '01a18320-adbc-7134-ad38-2cd5e541cd50';
    $splitMessage['lifecycle']['stage_evidence']['uninstall-component']['forum_content']['forum_message_id'] = '01a18320-adbc-7134-ad38-2cd5e541cd50';
    $splitSlug = lifecycleProofReceipt();
    $splitSlug['lifecycle']['stage_evidence']['disabled-retain']['forum_content']['topic_slug'] = 'lifecycle-topic-e13e132f';
    $splitDigest = lifecycleProofReceipt();
    $splitDigest['lifecycle']['stage_evidence']['cache-parity']['digests']['definitions'] = str_repeat('1', 64);
    $changedCore = lifecycleProofReceipt();
    $changedCore['lifecycle']['stage_evidence']['core-only']['digests']['definitions'] = str_repeat('2', 64);
    $changedCore['lifecycle']['stage_evidence']['core-only']['digests']['core_body_sha256'] = str_repeat('3', 64);
    $changedExit = lifecycleProofReceipt();
    $changedExit['lifecycle']['commands'][0]['exit'] = 1;
    $changedPhp = lifecycleProofReceipt(['php_cli' => '8.4.1']);
    $renamedDigests = lifecycleProofReceipt();
    $forum = str_repeat('f', 64);
    $disabled = str_repeat('9', 64);

    foreach (['forum-installed', 'cache-parity', 'reinstalled', 'uninstall-component'] as $stage) {
        $renamedDigests['lifecycle']['stage_evidence'][$stage]['digests']['definitions'] = $forum;
    }
    $renamedDigests['lifecycle']['stage_evidence']['disabled-retain']['digests']['definitions'] = $disabled;

    expect(consumerReceiptProof($renamedDigests))->not->toBe($base)
        ->and(consumerReceiptProof($splitMessage))->not->toBe($base)
        ->and(consumerReceiptProof($splitSlug))->not->toBe($base)
        ->and(consumerReceiptProof($splitDigest))->not->toBe($base)
        ->and(consumerReceiptProof($changedCore))->not->toBe($base)
        ->and(consumerReceiptProof($changedExit))->not->toBe($base)
        ->and(consumerReceiptProof($changedPhp))->not->toBe($base);
});

test('normalises only the disposable install root inside a definitions fingerprint', function (): void {
    require_once dirname(__DIR__, 3).'/tests/Consumer/lifecycle-rules.php';
    $suffix = static fn (string $root): string => json_encode([
        'plugins' => [
            'route_file' => $root.'/vendor/axiomasoft/chatom-forum/routes/api.php',
            'resource_root' => $root.'/vendor/axiomasoft/chatom-forum/resources',
        ],
        'settings' => ['forum' => true],
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $first = '/tmp/consumer-work/cell-php84-l13-sqlite-forum-lifecycle.hIfRpP';
    $second = '/tmp/consumer-work/cell-php84-l13-sqlite-forum-lifecycle.zFgEbO';
    $changed = json_encode([
        'plugins' => [
            'route_file' => $first.'/vendor/axiomasoft/chatom-forum/routes/web.php',
            'resource_root' => $first.'/vendor/axiomasoft/chatom-forum/resources',
        ],
        'settings' => ['forum' => false],
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

    expect(consumerDefinitionsFingerprint($suffix($first), $first))->toBe(consumerDefinitionsFingerprint($suffix($second), $second))
        ->and(consumerDefinitionsFingerprint($changed, $first))->not->toBe(consumerDefinitionsFingerprint($suffix($first), $first));
});
