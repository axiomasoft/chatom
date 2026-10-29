<?php

declare(strict_types=1);

/**
 * Packed core → forum lifecycle, copied into a disposable Laravel application.
 * It uses the installed archives only. Observations go through public operations,
 * HTTP and the schema commands; registry reads are test observation.
 *
 * Stages: set-disabled, clear-disabled, core-only, forum-installed, cache-parity,
 * disabled-retain, code-removed, reinstalled, uninstall-component, core-after-removal,
 * fresh-reinstall.
 */

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Configuration\Internal\Services\ConfigurationCompiler;
use Chatom\Configuration\Internal\Services\DefinitionsCodec;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Forum\ForumPlugin;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\FindMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\SendMessage;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;

require_once __DIR__.'/lifecycle-rules.php';

const LIFECYCLE_BODY = 'consumer lifecycle core';

function lifecycleFail(string $message): never
{
    fwrite(STDERR, "lifecycle: {$message}\n");
    exit(1);
}

function lifecycleStatePath(): string
{
    return getcwd().'/lifecycle-state.json';
}

function lifecycleReportPath(): string
{
    return getcwd().'/lifecycle-report.json';
}

/** @return array<string, mixed> */
function lifecycleReadJson(string $path): array
{
    if (! is_file($path)) {
        return [];
    }

    $decoded = json_decode((string) file_get_contents($path), true);

    return is_array($decoded) ? $decoded : [];
}

/** @param array<string, mixed> $state */
function lifecycleWriteState(array $state): void
{
    file_put_contents(lifecycleStatePath(), json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
}

/**
 * @param  array<string, mixed>  $patch
 */
function lifecycleWriteReport(array $patch): void
{
    $report = lifecycleReadJson(lifecycleReportPath());
    $commands = is_array($report['commands'] ?? null) ? $report['commands'] : [];
    $evidence = is_array($report['stage_evidence'] ?? null) ? $report['stage_evidence'] : [];
    $stages = is_array($report['stages'] ?? null) ? $report['stages'] : [];
    $report = array_replace($report, $patch);

    if (isset($patch['stage_evidence']) && is_array($patch['stage_evidence'])) {
        $report['stage_evidence'] = array_replace($evidence, $patch['stage_evidence']);
    }

    if (isset($patch['stages']) && is_array($patch['stages'])) {
        $report['stages'] = array_replace($stages, $patch['stages']);
    }

    $report['commands'] = isset($patch['commands']) && is_array($patch['commands']) && $patch['commands'] !== []
        ? array_values($patch['commands'])
        : array_values($commands);
    $report['historical_compatibility'] = false;
    file_put_contents(lifecycleReportPath(), json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
}

function lifecycleAppendCommand(string $stage, string $name, int $exit): void
{
    $report = lifecycleReadJson(lifecycleReportPath());
    $commands = is_array($report['commands'] ?? null) ? $report['commands'] : [];
    $commands[] = ['stage' => $stage, 'name' => $name, 'exit' => $exit];
    $report['commands'] = $commands;
    file_put_contents(lifecycleReportPath(), json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
}

/** @return array<string, string> */
function lifecycleInstalledPackages(): array
{
    $path = getcwd().'/vendor/composer/installed.json';

    if (! is_file($path)) {
        return [];
    }

    $decoded = json_decode((string) file_get_contents($path), true);
    $packages = is_array($decoded) ? ($decoded['packages'] ?? $decoded) : [];
    $installed = [];

    foreach ($packages as $package) {
        if (! is_array($package)) {
            continue;
        }

        $name = (string) ($package['name'] ?? '');

        if (str_starts_with($name, 'axiomasoft/chatom')) {
            $installed[$name] = (string) ($package['version'] ?? '');
        }
    }

    ksort($installed);

    return $installed;
}

/**
 * Same bytes as ConfigurationCompiler's digest after the disposable install
 * root is replaced. Route file and resource root paths are that root.
 */
function lifecycleDefinitionsFingerprint(object $definitions): string
{
    $codec = new DefinitionsCodec;
    $payload = [
        'settings' => $codec->encode($definitions->settings),
        'spaces' => (new ReflectionMethod(ConfigurationCompiler::class, 'spaceDigest'))->invoke(null, $definitions->spaces->all()),
        'capabilities' => (new ReflectionMethod(ConfigurationCompiler::class, 'capabilityDigest'))->invoke(null, $definitions->capabilities),
        'pipelines' => $codec->encode($definitions->pipelines),
        'compiled_schema' => $codec->encode($definitions->compiledSchema),
        'plugins' => $codec->encode($definitions->plugins),
    ];
    $canonical = (new ReflectionMethod(ConfigurationCompiler::class, 'canonicalize'))->invoke(null, $payload);
    $json = json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $root = realpath(getcwd()) ?: getcwd();

    return consumerDefinitionsFingerprint($json, $root);
}

/** @return array<string, mixed> */
function lifecycleSourceIdentities(): array
{
    $path = getcwd().'/lifecycle-identities.json';

    if (! is_file($path)) {
        return [];
    }

    $decoded = json_decode((string) file_get_contents($path), true);

    return is_array($decoded) ? $decoded : [];
}

/**
 * @param  array<string, mixed>  $observation
 * @param  array{ok: bool, problems: list<string>, state: array<string, mixed>, lines: list<string>}  $result
 * @return array<string, mixed>
 */
function lifecycleStageSnapshot(string $stage, array $observation, array $result): array
{
    $journal = array_values(array_map('strval', $observation['journal'] ?? []));

    return [
        'stage' => $stage,
        'ok' => $result['ok'],
        'problems' => $result['problems'],
        'registry' => array_values($observation['registry'] ?? []),
        'status' => array_values($observation['status'] ?? []),
        'journal' => $journal,
        'journal_counts' => $journal === [] ? new stdClass : array_count_values($journal),
        'digests' => [
            'definitions' => (string) ($observation['definitions_digest'] ?? ''),
            'definitions_raw' => (string) ($observation['definitions_digest_raw'] ?? ''),
            'core_body_sha256' => (string) ($observation['core_body_sha256'] ?? ''),
            'route_contract' => (string) ($observation['route_contract_sha256'] ?? ''),
            'core_route_contract' => (string) ($observation['core_route_contract_sha256'] ?? ''),
            'default_core_schema' => (string) ($observation['default_core_schema_sha256'] ?? ''),
            'first_post' => (string) (($observation['forum_content']['first_post_sha256'] ?? '')),
        ],
        'forum_content' => is_array($observation['forum_content'] ?? null) ? $observation['forum_content'] : [],
        'forum_schema_state' => (string) ($observation['forum_schema_state'] ?? ''),
        'identities' => [
            'source' => lifecycleSourceIdentities(),
            'installed' => lifecycleInstalledPackages(),
        ],
    ];
}

/**
 * @param  array<string, mixed>  $observation
 * @param  array{ok: bool, problems: list<string>, state: array<string, mixed>, lines: list<string>}  $result
 */
function lifecycleRecordStage(string $stage, array $observation, array $result): void
{
    if ($result['ok']) {
        lifecycleWriteState($result['state']);
    }

    lifecycleWriteReport([
        'stages' => [$stage => $result['ok'] ? 'ok' : 'failed'],
        'stage_evidence' => [$stage => lifecycleStageSnapshot($stage, $observation, $result)],
        'core_digest_stable' => ! in_array('default-space core body_sha256 changed', $result['problems'], true)
            && ! in_array('default-space core message_id changed', $result['problems'], true),
        'problems' => $result['problems'],
    ]);
}

function lifecycleRewriteDisabled(array $ids): void
{
    $path = getcwd().'/config/chatom.php';
    $source = is_file($path) ? (string) file_get_contents($path) : '';
    $encoded = $ids === [] ? '[]' : '['.implode(', ', array_map(static fn (string $id): string => var_export($id, true), $ids)).']';
    $updated = preg_replace("/'disabled'\\s*=>\\s*\\[[^\\]]*\\],/", "'disabled' => {$encoded},", $source, 1, $count);

    if ($count !== 1 || ! is_string($updated)) {
        lifecycleFail('config/chatom.php has no plugins.disabled list to rewrite');
    }

    file_put_contents($path, $updated);
}

/** @return list<array{name: string, methods: list<string>, uri: string}> */
function lifecycleRoutes(): array
{
    $routes = [];

    foreach (Route::getRoutes() as $route) {
        $routes[] = [
            'name' => (string) $route->getName(),
            'methods' => array_values($route->methods()),
            'uri' => $route->uri(),
        ];
    }

    return $routes;
}

/** @return list<string> */
function lifecycleForumRouteNames(): array
{
    return array_values(array_filter(
        array_map(static fn (array $route): string => $route['name'], lifecycleRoutes()),
        static fn (string $name): bool => str_starts_with($name, 'chatom.forum'),
    ));
}

/** @return list<array<string, mixed>> */
function lifecycleStatusRows(): array
{
    $code = Artisan::call('chatom:schema:status', ['--json' => true]);
    $decoded = json_decode(Artisan::output(), true);

    if (! is_array($decoded)) {
        lifecycleFail('schema status did not return JSON (exit '.$code.')');
    }

    return $decoded;
}

/** @return list<array<string, mixed>> */
function lifecycleDoctorRows(): array
{
    Artisan::call('chatom:schema:doctor', ['--json' => true]);
    $decoded = json_decode(Artisan::output(), true);

    return is_array($decoded) ? $decoded : [];
}

function lifecycleBoot(): mixed
{
    $autoload = getcwd().'/vendor/autoload.php';
    $bootstrap = getcwd().'/bootstrap/app.php';

    if (! is_file($autoload) || ! is_file($bootstrap)) {
        lifecycleFail('missing vendor/autoload.php or bootstrap/app.php');
    }

    require $autoload;

    // The consumer classmap is not loaded until the line above. Declaring these classes earlier
    // makes PHP look up Actor before Composer can provide it (the V4–V6 fatal).
    if (! class_exists(LifecycleActor::class, false)) {
        require __DIR__.'/lifecycle-actors.php';
    }
    $app = require $bootstrap;
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    ChatomConfig::set('chatom.actors.providers', [LifecycleActors::class]);
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    $app->make('config')->set('queue.default', 'sync');

    return $app;
}

/** @return array{id: string, channel: string, body_sha256: string} */
function lifecycleCoreMessage(mixed $app, ?string $existingId): array
{
    $messages = $app->make(Messages::class);

    if ($existingId === null) {
        $ref = ActorRef::of('smoke', 'owner');
        $channel = $app->make(Channels::class)->create(new CreateChannel(type: 'messaging', createdBy: $ref, name: 'consumer-lifecycle'));
        $sent = $messages->send(new SendMessage(channel: $channel->id, sender: $ref, content: MessageDocument::fromPlainText(LIFECYCLE_BODY)))->message;
        $id = (string) $sent->id->value;
        $channelId = (string) $channel->id->value;
    } else {
        $id = $existingId;
        $channelId = '';
    }

    $view = $messages->find(new FindMessage(MessageId::from($id)));

    return [
        'id' => $id,
        'channel' => $channelId !== '' ? $channelId : (string) $view->channel->value,
        'body_sha256' => hash('sha256', $view->body),
    ];
}

/**
 * @param  list<array<string, mixed>>  $registry
 * @return array<string, list<string>>
 */
function lifecyclePhysicalTables(mixed $runner, mixed $schema, array $registry, string $spaceId): array
{
    unset($runner, $schema);

    return consumerLifecyclePhysicalTables($registry, $spaceId);
}

function lifecycleHasTables(mixed $app, array $tables): bool
{
    if ($tables === []) {
        return false;
    }

    $schema = $app->make('db')->connection()->getSchemaBuilder();

    foreach ($tables as $table) {
        if (! $schema->hasTable($table)) {
            return false;
        }
    }

    return true;
}

function lifecycleTableEnding(array $tables, string $suffix): ?string
{
    foreach ($tables as $table) {
        if (is_string($table) && str_ends_with($table, $suffix)) {
            return $table;
        }
    }

    return null;
}

/**
 * Topic, channel and first-post identity from the tables the stage can see.
 * A missing first post or a changed body changes the digest. Forum-owned
 * tables may already be gone; the saved id is then read from the core message.
 *
 * @param  array<string, mixed>  $state
 * @return array<string, string>
 */
function lifecycleObserveForumContent(mixed $app, array $state): array
{
    $saved = is_array($state['forum_content'] ?? null) ? $state['forum_content'] : [];
    $tables = is_array($state['forum_tables'] ?? null) ? $state['forum_tables'] : ['forum' => [], 'core' => []];
    $db = $app->make('db');
    $schema = $db->connection()->getSchemaBuilder();
    $topics = lifecycleTableEnding($tables['forum'] ?? [], '_topics');
    $messages = lifecycleTableEnding($tables['core'] ?? [], '_messages');
    $channels = lifecycleTableEnding($tables['core'] ?? [], '_channels');
    $content = [
        'topic_slug' => '',
        'topic_channel_id' => '',
        'first_message_id' => '',
        'first_post_sha256' => '',
        'forum_channel_id' => '',
        'forum_message_id' => '',
        'forum_message_sha256' => '',
    ];
    $slug = (string) ($state['topic_slug'] ?? ($saved['topic_slug'] ?? ''));

    if ($topics !== null && $slug !== '' && $schema->hasTable($topics)) {
        $topic = $db->table($topics)->where('slug', $slug)->first();

        if ($topic !== null) {
            $content['topic_slug'] = (string) $topic->slug;
            $content['topic_channel_id'] = (string) $topic->channel_id;
            $content['first_message_id'] = (string) ($topic->first_message_id ?? '');
            $content['forum_channel_id'] = $content['topic_channel_id'];
        }
    }

    if ($content['forum_channel_id'] === '') {
        $content['forum_channel_id'] = (string) ($saved['forum_channel_id'] ?? '');
    }

    if ($channels !== null && $content['forum_channel_id'] !== '' && $schema->hasTable($channels)) {
        $channel = $db->table($channels)->where('id', $content['forum_channel_id'])->first();

        if ($channel === null) {
            $content['forum_channel_id'] = '';
        }
    }

    $messageId = $content['first_message_id'] !== ''
        ? $content['first_message_id']
        : (string) ($saved['first_message_id'] ?? '');

    if ($messages !== null && $messageId !== '' && $schema->hasTable($messages)) {
        $message = $db->table($messages)->where('id', $messageId)->first();

        if ($message !== null) {
            $hash = hash('sha256', (string) ($message->body ?? ''));
            $content['forum_message_id'] = (string) $message->id;
            $content['forum_message_sha256'] = $hash;

            if ($content['first_message_id'] !== '') {
                $content['first_post_sha256'] = $hash;
            }
        }
    }

    return $content;
}

/** @return list<string> */
function lifecycleMigrationJournal(mixed $connection): array
{
    if (! $connection->getSchemaBuilder()->hasTable('migrations')) {
        return [];
    }

    return array_map(
        static fn (mixed $name): string => (string) $name,
        $connection->table('migrations')->orderBy('id')->pluck('migration')->all(),
    );
}

function lifecycleForumChannelRows(mixed $app, array $state): int
{
    $channels = null;

    foreach ($state['forum_tables']['core'] ?? [] as $table) {
        if (str_ends_with((string) $table, '_channels')) {
            $channels = (string) $table;
        }
    }

    if ($channels === null || ! $app->make('db')->connection()->getSchemaBuilder()->hasTable($channels)) {
        return 0;
    }

    return (int) $app->make('db')->table($channels)->count();
}

/** @param array<string, mixed> $observation */
function lifecycleFinish(string $stage, array $observation, array $state): void
{
    $rule = $stage === 'cache-parity-cleared' ? 'cache-parity' : $stage;
    $result = consumerLifecycleEvaluate($rule, $observation, $state);
    lifecycleRecordStage($stage, $observation, $result);

    foreach ($result['lines'] as $line) {
        if ($stage !== $rule && $line === 'lifecycle: stage='.$rule.' ok') {
            $line = 'lifecycle: stage='.$stage.' ok';
        }
        fwrite(STDOUT, $line."\n");
    }

    if (! $result['ok']) {
        lifecycleFail(implode('; ', $result['problems']));
    }
}

if (PHP_SAPI !== 'cli' || ! isset($_SERVER['SCRIPT_FILENAME']) || realpath((string) $_SERVER['SCRIPT_FILENAME']) !== realpath(__FILE__)) {
    return;
}

$stage = $argv[1] ?? '';

if ($stage === 'set-disabled') {
    lifecycleRewriteDisabled(['chatom.forum']);
    lifecycleRecordStage('set-disabled', [], ['ok' => true, 'problems' => [], 'state' => lifecycleReadJson(lifecycleStatePath()), 'lines' => []]);
    fwrite(STDOUT, "lifecycle: stage=set-disabled ok\n");
    exit(0);
}

if ($stage === 'clear-disabled') {
    lifecycleRewriteDisabled([]);
    lifecycleRecordStage('clear-disabled', [], ['ok' => true, 'problems' => [], 'state' => lifecycleReadJson(lifecycleStatePath()), 'lines' => []]);
    fwrite(STDOUT, "lifecycle: stage=clear-disabled ok\n");
    exit(0);
}

if ($stage === '') {
    lifecycleFail('usage: lifecycle.php <stage>');
}

try {
    $state = lifecycleReadJson(lifecycleStatePath());
    $app = lifecycleBoot();
    $definitions = $app->make(RuntimeDefinitions::class);
    $runner = new SchemaStepRunner($definitions->compiledSchema, $app->make('db'));
    $registry = $runner->registryRows();
    $routes = lifecycleRoutes();
    $status = lifecycleStatusRows();
    $existingId = isset($state['core']['message_id']) ? (string) $state['core']['message_id'] : null;
    $core = lifecycleCoreMessage($app, $existingId);
    $forumSpace = (string) ($state['forum_space'] ?? $app->make('config')->get('chatom-forum.space', 'forum'));
    $loaded = $app->getLoadedProviders();
    $graph = $app->make(PluginContributions::class)->graph()->order;
    $forumStates = [];

    foreach ($status as $row) {
        if (($row['component'] ?? '') === 'forum') {
            $forumStates[] = (string) ($row['state'] ?? '');
        }
    }

    $forumSchema = $forumStates !== [];
    $forumSchemaState = count(array_unique($forumStates)) === 1 ? ($forumStates[0] ?? '') : ($forumStates === [] ? '' : 'mixed');
    $productDoctor = Artisan::call('chatom:doctor', ['--json' => true]);
    $productDoctorRows = json_decode(Artisan::output(), true);
    $productFindings = is_array($productDoctorRows) ? ($productDoctorRows['findings'] ?? $productDoctorRows) : [];
    $doctorErrors = array_values(array_filter(
        is_array($productFindings) ? $productFindings : [],
        static fn (mixed $row): bool => is_array($row) && ($row['severity'] ?? null) === 'error',
    ));
    unset($productDoctor);
    $schemaDoctor = lifecycleDoctorRows();
    $warning = implode("\n", array_map(
        static fn (array $row): string => (string) ($row['finding'] ?? ''),
        array_values(array_filter($schemaDoctor, static fn (array $row): bool => ($row['severity'] ?? '') === 'warning')),
    ));
    $journal = lifecycleMigrationJournal($app->make('db')->connection());
    $tables = lifecyclePhysicalTables($runner, $definitions->compiledSchema, $registry, $forumSpace);

    if ($tables['forum'] !== [] || $tables['core'] !== []) {
        $state['forum_tables'] = $tables;
    }

    $observation = [
        'forum_class' => class_exists(ForumPlugin::class),
        'forum_provider' => isset($loaded['Chatom\\Forum\\ForumServiceProvider']),
        'forum_routes' => lifecycleForumRouteNames(),
        'forum_schema' => $forumSchema,
        'forum_schema_state' => $forumSchemaState,
        'graph' => $graph,
        'doctor_errors' => count($doctorErrors),
        'schema_warning' => $warning,
        'core_message_id' => $core['id'],
        'core_channel_id' => $core['channel'],
        'core_body_sha256' => $core['body_sha256'],
        'definitions_digest' => lifecycleDefinitionsFingerprint($definitions),
        'definitions_digest_raw' => $definitions->digest,
        'default_core_schema_sha256' => consumerLifecycleSchemaIdentity($status),
        'core_route_contract_sha256' => consumerLifecycleRouteContract($routes, true),
        'route_contract_sha256' => consumerLifecycleRouteContract($routes, false),
        'registry' => $registry,
        'status' => $status,
        'journal' => $journal,
        'forum_space' => $forumSpace,
        'forum_tables' => $state['forum_tables'] ?? $tables,
        'forum_content' => ($forumContent = lifecycleObserveForumContent($app, [
            'topic_slug' => $state['topic_slug'] ?? '',
            'forum_tables' => $state['forum_tables'] ?? $tables,
            'forum_content' => $state['forum_content'] ?? [],
        ])),
        'topic_present' => $forumContent['topic_slug'] !== '' && $forumContent['first_message_id'] !== '' && $forumContent['first_post_sha256'] !== '',
        'forum_owned_tables_present' => lifecycleHasTables($app, ($state['forum_tables']['forum'] ?? $tables['forum'])),
        'forum_core_tables_present' => lifecycleHasTables($app, ($state['forum_tables']['core'] ?? $tables['core'])),
        'forum_core_channel_rows' => lifecycleForumChannelRows($app, ['forum_tables' => $state['forum_tables'] ?? $tables]),
        'active_route_names' => array_map(static fn (array $route): string => $route['name'], $routes),
        'stale_route_cache' => is_file(getcwd().'/lifecycle-stale-routes.php') ? (string) file_get_contents(getcwd().'/lifecycle-stale-routes.php') : '',
        'migrate_output' => is_file(getcwd().'/migrate-reinstall.txt') ? (string) file_get_contents(getcwd().'/migrate-reinstall.txt') : '',
    ];

    if ($stage === 'forum-installed' && ($state['topic_slug'] ?? '') === '') {
        $prefix = (string) $app->make('config')->get('chatom.route.prefix', 'api/chatom');
        $http = $app->make(HttpKernel::class);
        $request = Request::create('/'.trim($prefix, '/').'/forum/topics', 'POST', server: [
            'HTTP_X_SMOKE_ACTOR' => 'owner', 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['title' => 'Lifecycle topic '.bin2hex(random_bytes(4)), 'body' => 'first post'], JSON_THROW_ON_ERROR));
        $response = $http->handle($request);
        $payload = json_decode((string) $response->getContent(), true);
        $http->terminate($request, $response);

        if ($response->getStatusCode() !== 201 || ! is_array($payload)) {
            lifecycleFail('forum create-topic answered '.$response->getStatusCode().': '.$response->getContent());
        }

        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;
        $observation['topic_slug'] = (string) ($data['slug'] ?? '');
        $observation['forum_channel_id'] = (string) ($data['channel_id'] ?? '');
        $state['topic_slug'] = $observation['topic_slug'];
        $state['forum_tables'] = $tables;
        $observation['forum_tables'] = $tables;
        $observation['forum_content'] = lifecycleObserveForumContent($app, $state);
        $observation['topic_present'] = $observation['forum_content']['topic_slug'] !== ''
            && $observation['forum_content']['first_message_id'] !== ''
            && $observation['forum_content']['first_post_sha256'] !== '';
        $observation['forum_core_channel_rows'] = lifecycleForumChannelRows($app, ['forum_tables' => $tables]);
    }

    if ($stage === 'uninstall-component') {
        $before = json_encode($registry);
        $dependent = Artisan::call('chatom:schema:uninstall', [
            '--space' => $forumSpace, '--component' => 'core', '--force' => true,
        ]);
        lifecycleAppendCommand($stage, 'chatom:schema:uninstall --space='.$forumSpace.' --component=core', $dependent);
        $dependentOutput = Artisan::output();
        $afterFailed = json_encode($runner->registryRows());
        $forumUninstall = Artisan::call('chatom:schema:uninstall', [
            '--space' => $forumSpace, '--component' => 'forum', '--force' => true,
        ]);
        lifecycleAppendCommand($stage, 'chatom:schema:uninstall --space='.$forumSpace.' --component=forum', $forumUninstall);

        if ($forumUninstall !== 0) {
            lifecycleFail('forum component uninstall failed: '.Artisan::output());
        }

        $registry = $runner->registryRows();
        $observation['registry'] = $registry;
        $observation['status'] = lifecycleStatusRows();
        $observation['journal'] = lifecycleMigrationJournal($app->make('db')->connection());
        $observation['dependent_uninstall_failed'] = $dependent !== 0 && str_contains($dependentOutput, 'SCHEMA_UNINSTALL_DEPENDENT');
        $observation['dependent_registry_unchanged'] = $before === $afterFailed;
        $observation['forum_owned_tables_present'] = lifecycleHasTables($app, $tables['forum'] !== [] ? $tables['forum'] : ($state['forum_tables']['forum'] ?? []));
        $observation['forum_core_tables_present'] = lifecycleHasTables($app, $tables['core'] !== [] ? $tables['core'] : ($state['forum_tables']['core'] ?? []));
        $observation['forum_core_channel_rows'] = lifecycleForumChannelRows($app, ['forum_tables' => $state['forum_tables'] ?? $tables]);
        $observation['forum_content'] = lifecycleObserveForumContent($app, [
            'topic_slug' => $state['topic_slug'] ?? '',
            'forum_tables' => $state['forum_tables'] ?? $tables,
            'forum_content' => $state['forum_content'] ?? [],
        ]);
        $core = lifecycleCoreMessage($app, (string) $state['core']['message_id']);
        $observation['core_message_id'] = $core['id'];
        $observation['core_channel_id'] = $core['channel'];
        $observation['core_body_sha256'] = $core['body_sha256'];
    }

    lifecycleFinish($stage, $observation, $state);
} catch (Throwable $exception) {
    if ($exception instanceof RuntimeException && str_starts_with($exception->getMessage(), 'lifecycle:')) {
        throw $exception;
    }
    fwrite(STDERR, 'lifecycle: failed '.$exception::class.': '.$exception->getMessage()."\n".$exception->getTraceAsString()."\n");
    exit(1);
}
