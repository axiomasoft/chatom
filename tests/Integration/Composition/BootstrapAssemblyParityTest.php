<?php

declare(strict_types=1);

use Chatom\ChatomServiceProvider;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Contributions\ForumContributions;
use Chatom\Forum\Internal\Contributions\ForumFoundationContribution;
use Chatom\Forum\Moderation\Internal\Contributions\ForumModerationContribution;
use Chatom\Forum\Ranking\Internal\Contributions\ForumRankingContribution;
use Chatom\Forum\ReadState\Internal\Contributions\ForumReadStateContribution;
use Chatom\Forum\Search\Internal\Contributions\ForumSearchContribution;
use Chatom\Forum\Subscriptions\Internal\Contributions\ForumSubscriptionContribution;
use Chatom\Forum\Topics\Internal\Contributions\ForumTopicContribution;
use Chatom\Forum\Votes\Internal\Contributions\ForumVoteContribution;
use Chatom\Messages\Exceptions\RateLimitExceededException;
use Chatom\Operations\Pipeline\OperationDefinition;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Plugins\Plugins;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Fixtures\Plugins\GraphSnapshot;
use Chatom\Tests\Support\Bootstrap\HostApplication;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

pest()->group('database-free');

/**
 * Operation and stage ids from one concrete register() call.
 *
 * @param  callable(PluginRegistrar): void  $register
 * @return array{operations: list<string>, stages: list<string>}
 */
function assemblyRegistrarIds(callable $register): array
{
    $registrar = new PluginRegistrar(ForumPlugin::ID);
    $register($registrar);
    $declarations = $registrar->declarations();

    return [
        'operations' => array_map(
            static fn (OperationDefinition $operation): string => $operation->id,
            $declarations['operations'] ?? [],
        ),
        'stages' => array_map(
            static fn (StageDefinition $stage): string => $stage->id,
            $declarations['stages'] ?? [],
        ),
    ];
}

/**
 * Live declarations of each forum assembly owner, each on its own registrar.
 *
 * @return array<string, array{operations: list<string>, stages: list<string>}>
 */
function assemblyOwnedDeclarations(): array
{
    $packageRoot = dirname(__DIR__, 3).'/packages/forum';

    return [
        'foundation' => assemblyRegistrarIds(static fn (PluginRegistrar $registrar) => ForumFoundationContribution::register($registrar, $packageRoot)),
        'topic' => assemblyRegistrarIds(ForumTopicContribution::register(...)),
        'moderation' => assemblyRegistrarIds(ForumModerationContribution::register(...)),
        'vote' => assemblyRegistrarIds(ForumVoteContribution::register(...)),
        'subscription' => assemblyRegistrarIds(ForumSubscriptionContribution::register(...)),
        'read-state' => assemblyRegistrarIds(ForumReadStateContribution::register(...)),
        'search' => assemblyRegistrarIds(ForumSearchContribution::register(...)),
        'ranking' => assemblyRegistrarIds(ForumRankingContribution::register(...)),
    ];
}

/**
 * Canonical operation and stage ids from the forum assembly map.
 *
 * @return array<string, array{operations: list<string>, stages: list<string>}>
 */
function assemblyExpectedDeclarations(): array
{
    return [
        'foundation' => [
            'operations' => [],
            'stages' => [
                'forum.content-limits',
                'forum.record-integration-events',
                'forum.lock-post-authority',
                'forum.lock-channel-authority',
                'forum.record-audit',
            ],
        ],
        'topic' => [
            'operations' => [ForumPlugin::CREATE_TOPIC, ForumPlugin::ACCEPT_ANSWER],
            'stages' => [
                'forum.reauthorize-post-answer',
                'forum.authorize-create-topic',
                'forum.reauthorize-create-topic',
                'forum.validate-create-topic',
                'forum.persist-create-topic',
                'forum.authorize-accept-answer',
                'forum.reauthorize-accept-answer',
                'forum.persist-accept-answer',
            ],
        ],
        'moderation' => [
            'operations' => [ForumPlugin::FLAG_POST, ForumPlugin::HIDE_POST, ForumPlugin::RESTORE_POST, ForumPlugin::RESOLVE_FLAG],
            'stages' => [
                'forum.reauthorize-post-moderation',
                'forum.authorize-moderation',
                'forum.reauthorize-moderation',
                'forum.persist-flag-post',
                'forum.persist-hide-post',
                'forum.persist-restore-post',
                'forum.persist-resolve-flag',
            ],
        ],
        'vote' => [
            'operations' => [ForumPlugin::CAST_VOTE],
            'stages' => [
                'forum.reauthorize-post-vote',
                'forum.authorize-vote',
                'forum.reauthorize-vote',
                'forum.persist-cast-vote',
            ],
        ],
        'subscription' => [
            'operations' => [ForumPlugin::SET_SUBSCRIPTION, ForumPlugin::DELETE_SUBSCRIPTION],
            'stages' => [
                'forum.authorize-subscription',
                'forum.reauthorize-subscription',
                'forum.persist-set-subscription',
                'forum.persist-delete-subscription',
            ],
        ],
        'read-state' => [
            'operations' => [ForumPlugin::MARK_READ],
            'stages' => [
                'forum.authorize-read',
                'forum.reauthorize-read',
                'forum.persist-mark-read',
            ],
        ],
        'search' => [
            'operations' => [],
            'stages' => [
                'forum.project-search',
                'forum.project-owned-search',
                'forum.retract-private-search',
            ],
        ],
        'ranking' => [
            'operations' => [],
            'stages' => [
                'forum.mark-rerank',
                'forum.mark-rerank-deleted',
                'forum.rescore-deleted',
            ],
        ],
    ];
}

/** @return list<string> */
function assemblyProviderNames(string $source): array
{
    preg_match_all('/class\s+(\w+)\s+extends\s+ServiceProvider\b/', $source, $matches);

    return $matches[1];
}

/** @return list<string> */
function assemblyCoreProviderClasses(): array
{
    $found = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3).'/packages/core/src', FilesystemIterator::SKIP_DOTS)) as $file) {
        if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
            continue;
        }

        $found = [...$found, ...assemblyProviderNames((string) file_get_contents($file->getPathname()))];
    }
    sort($found);

    return $found;
}

/**
 * @return array<string, mixed>
 */
function assemblyLiveSurface(): array
{
    $scoped = (fn (): array => $this->scopedInstances)->call(app());
    $bindings = [];

    foreach (app()->getBindings() as $abstract => $binding) {
        if (! is_string($abstract) || (! str_starts_with($abstract, 'Chatom\\') && ! str_starts_with($abstract, 'chatom'))) {
            continue;
        }

        $concrete = $binding['concrete'] ?? null;
        $target = null;

        if ($concrete instanceof Closure) {
            $uses = (new ReflectionFunction($concrete))->getStaticVariables();
            $target = is_string($uses['concrete'] ?? null) ? $uses['concrete'] : null;
        }

        $bindings[] = [
            'abstract' => $abstract,
            'shared' => (bool) ($binding['shared'] ?? false),
            'scoped' => in_array($abstract, $scoped, true),
            'concrete' => is_string($concrete) ? $concrete : ($target ?? 'factory'),
        ];
    }
    usort($bindings, static fn (array $left, array $right): int => $left['abstract'] <=> $right['abstract']);

    $aliases = [];

    foreach ((fn (): array => $this->aliases)->call(app()) as $alias => $target) {
        if (str_starts_with($alias, 'Chatom\\') || str_starts_with($alias, 'chatom') || str_starts_with((string) $target, 'Chatom\\')) {
            $aliases[$alias] = $target;
        }
    }
    ksort($aliases);

    $contextual = [];

    foreach (app()->contextual as $concrete => $needs) {
        foreach (array_keys($needs) as $need) {
            $contextual[] = $concrete.' needs '.$need;
        }
    }
    sort($contextual);

    $tags = [];

    foreach ((fn (): array => $this->tags)->call(app()) as $tag => $abstracts) {
        if (! str_starts_with((string) $tag, 'chatom')) {
            continue;
        }
        $tags[$tag] = array_values($abstracts);
    }
    ksort($tags);

    $commands = array_values(array_filter(array_keys(Artisan::all()), static fn (string $name): bool => str_starts_with($name, 'chatom')));
    sort($commands);
    $groups = ServiceProvider::publishableGroups();
    sort($groups);

    return [
        'config_sections' => ChatomServiceProvider::CONFIG_SECTIONS,
        'publish_groups' => $groups,
        'commands' => $commands,
        'providers' => json_decode((string) file_get_contents(dirname(__DIR__, 3).'/packages/core/composer.json'), true, flags: JSON_THROW_ON_ERROR)['extra']['laravel']['providers'],
        'plugins' => Plugins::registered(app()),
        'aliases' => $aliases,
        'bindings' => $bindings,
        'contextual' => $contextual,
        'tags' => $tags,
        'errors' => assemblyRenderedErrors(),
    ];
}

/** @return array<string, array{status: int, body: string, headers: array<string, string|null>}> */
function assemblyRenderedErrors(): array
{
    $handler = app(ExceptionHandler::class);
    $render = static function (Throwable $exception, string $name) use ($handler): array {
        $request = Request::create('/capture', 'GET');
        $route = new Route(['GET'], '/capture', static fn (): string => '');
        $route->name($name);
        $request->setRouteResolver(static fn (): Route => $route);
        $response = $handler->render($request, $exception);
        $type = $response->headers->get('content-type');

        return [
            'status' => $response->getStatusCode(),
            'body' => is_string($type) && str_contains($type, 'text/html') ? 'html' : (string) $response->getContent(),
            'headers' => [
                'content-type' => $type,
                'retry-after' => $response->headers->get('retry-after'),
            ],
        ];
    };

    return [
        'not_found' => $render(new NotFoundHttpException('missing'), 'chatom.missing'),
        'foreign' => $render(new NotFoundHttpException('missing'), 'other.missing'),
        'unauthenticated' => $render(new AuthenticationException('login'), 'chatom.private'),
        'validation' => $render(ValidationException::withMessages(['title' => ['required']]), 'chatom.store'),
        'rate_limit' => $render(new RateLimitExceededException(7), 'chatom.send'),
    ];
}

it('preserves the normalized core and forum graph captured before the assembly split', function (): void {
    $root = dirname(__DIR__, 3);
    $surface = json_decode((string) file_get_contents($root.'/tests/Fixtures/Composition/assembly-surface.json'), true, flags: JSON_THROW_ON_ERROR);
    $core = app(DefinitionsLoader::class)->compileWith(['chatom.plugins.disabled' => HostApplication::PACKAGE_IDS]);
    $operations = [
        ForumPlugin::CREATE_TOPIC,
        ForumPlugin::ACCEPT_ANSWER,
        ForumPlugin::CAST_VOTE,
        ForumPlugin::FLAG_POST,
        ForumPlugin::HIDE_POST,
        ForumPlugin::RESTORE_POST,
        ForumPlugin::RESOLVE_FLAG,
        ForumPlugin::SET_SUBSCRIPTION,
        ForumPlugin::DELETE_SUBSCRIPTION,
        ForumPlugin::MARK_READ,
    ];
    $graph = app(RuntimeDefinitions::class)->plugins;

    if (getenv('UPDATE_PLUGIN_GRAPH_GOLDEN') === '1') {
        // Explicit semantic HTTP migration: new descriptors/catalogue and the Forum HTTP settings binding.
        file_put_contents($root.'/tests/Fixtures/Plugins/compiled-graph.json', GraphSnapshot::encode($graph));
        file_put_contents($root.'/tests/Fixtures/Composition/core-only-graph.json', GraphSnapshot::encode($core->plugins));
        $surface = assemblyLiveSurface();
        file_put_contents($root.'/tests/Fixtures/Composition/assembly-surface.json', json_encode($surface, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    }
    $forumOperations = array_values(array_filter(
        array_map(static fn ($operation): string => $operation->id, $graph->operations),
        static fn (string $id): bool => str_starts_with($id, 'forum.'),
    ));
    sort($forumOperations);
    $expectedOperations = $operations;
    sort($expectedOperations);

    $liveSurface = assemblyLiveSurface();
    $encodedGraph = GraphSnapshot::encode($graph);
    $encodedCore = GraphSnapshot::encode($core->plugins);

    expect(GraphSnapshot::encode($graph))->toBe(file_get_contents($root.'/tests/Fixtures/Plugins/compiled-graph.json'))
        ->and(GraphSnapshot::encode($core->plugins))->toBe(file_get_contents($root.'/tests/Fixtures/Composition/core-only-graph.json'))
        ->and($liveSurface)->toBe($surface)
        ->and($forumOperations)->toBe($expectedOperations)
        ->and(array_map(static fn ($stage): string => $stage->id, ForumPlugin::stages()))->toBe([
            'forum.content-limits',
            'forum.mark-rerank',
            'forum.mark-rerank-deleted',
            'forum.rescore-deleted',
            'forum.project-search',
            'forum.project-owned-search',
            'forum.retract-private-search',
        ]);

    $persistCounts = [];

    foreach ($operations as $operation) {
        $persists = array_values(array_filter(
            $graph->stages,
            static fn ($stage): bool => $stage->phase === Phase::Persist && in_array($operation, $stage->operations, true),
        ));
        expect($persists)->toHaveCount(1, $operation);
        $persistCounts[$operation] = count($persists);
    }

    $counts = array_count_values(array_map(static fn ($stage): string => $stage->id, $graph->stages));

    expect($counts['forum.authorize-moderation'])->toBe(1)
        ->and($counts['forum.reauthorize-moderation'])->toBe(1)
        ->and($counts['forum.authorize-subscription'])->toBe(1)
        ->and($counts['forum.reauthorize-subscription'])->toBe(1)
        ->and($counts['forum.record-audit'])->toBe(1);
    ConformanceProofControl::verify('tests/Integration/Composition/BootstrapAssemblyParityTest.php::preserves the normalized core and forum graph captured before the assembly split', 'bootstrap-assembly-graph/v1', [
        'graph_sha256' => hash('sha256', $encodedGraph), 'core_graph_sha256' => hash('sha256', $encodedCore),
        'surface_sha256' => hash('sha256', json_encode($liveSurface, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
        'forum_operations' => $forumOperations, 'forum_facade_stages' => array_map(static fn ($stage): string => $stage->id, ForumPlugin::stages()),
        'persist_stage_counts' => $persistCounts,
        'stage_counts' => array_intersect_key($counts, array_flip(['forum.authorize-moderation', 'forum.reauthorize-moderation', 'forum.authorize-subscription', 'forum.reauthorize-subscription', 'forum.record-audit'])),
        'outcome' => $encodedGraph === file_get_contents($root.'/tests/Fixtures/Plugins/compiled-graph.json')
            && $encodedCore === file_get_contents($root.'/tests/Fixtures/Composition/core-only-graph.json') && $liveSurface === $surface ? 'accepted' : 'rejected',
        'diagnostic' => '',
    ]);
});

it('rejects a second auto-discovered core provider', function (): void {
    $discovered = assemblyCoreProviderClasses();
    $injected = assemblyProviderNames("final class PolicyBootstrap extends ServiceProvider\n{\n}\n");
    $withInjected = [...$discovered, ...$injected];
    sort($withInjected);
    $second = array_values(array_diff($withInjected, ['ChatomServiceProvider']));

    expect(assemblyCoreProviderClasses())->toBe(['ChatomServiceProvider'])
        ->and(json_decode((string) file_get_contents(dirname(__DIR__, 3).'/packages/core/composer.json'), true, flags: JSON_THROW_ON_ERROR)['extra']['laravel']['providers'])->toBe([ChatomServiceProvider::class])
        ->and(assemblyProviderNames("final class PolicyBootstrap extends ServiceProvider\n{\n}\n"))->toBe(['PolicyBootstrap'])
        ->and(in_array('PolicyBootstrap', assemblyCoreProviderClasses(), true))->toBeFalse();
    ConformanceProofControl::verify('tests/Integration/Composition/BootstrapAssemblyParityTest.php::rejects a second auto-discovered core provider', 'bootstrap-assembly-providers/v1', [
        'discovered' => $discovered, 'composer_providers' => json_decode((string) file_get_contents(dirname(__DIR__, 3).'/packages/core/composer.json'), true, flags: JSON_THROW_ON_ERROR)['extra']['laravel']['providers'],
        'injected' => $injected, 'second_providers' => $second,
        'outcome' => $second === [] ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", $second),
    ]);
});

it('keeps forum contributions in their owning modules', function (): void {
    $plugin = (string) file_get_contents(dirname(__DIR__, 3).'/packages/forum/src/ForumPlugin.php');
    $owned = assemblyOwnedDeclarations();

    expect($plugin)->toContain('ForumContributions::register($registrar, dirname(__FILE__, 2))')
        ->and($plugin)->not->toContain('StageDefinition::make(')
        ->and($plugin)->toContain('return ForumContributions::messageStages()')
        ->and($plugin)->toContain('return ForumFoundationContribution::channelType()')
        ->and(assemblyOwnedDeclarations())->toBe(assemblyExpectedDeclarations());
    ConformanceProofControl::verify('tests/Integration/Composition/BootstrapAssemblyParityTest.php::keeps forum contributions in their owning modules', 'bootstrap-assembly-owners/v1', [
        'owned' => $owned,
        'plugin_stage_definition_make' => substr_count($plugin, 'StageDefinition::make('),
        'plugin_contributions_register' => substr_count($plugin, 'ForumContributions::register($registrar, dirname(__FILE__, 2))'),
        'plugin_message_stages' => substr_count($plugin, 'return ForumContributions::messageStages()'),
        'plugin_channel_type' => substr_count($plugin, 'return ForumFoundationContribution::channelType()'),
        'outcome' => $owned === assemblyExpectedDeclarations() ? 'accepted' : 'rejected', 'diagnostic' => '',
    ]);
});

it('rejects a forum contribution outside the fixed module list', function (): void {
    $expected = assemblyExpectedDeclarations();
    $live = assemblyOwnedDeclarations();
    $modules = array_diff_key($expected, ['foundation' => true]);
    $foreignOperations = array_merge(...array_column($modules, 'operations'));
    $foreignStages = array_merge(...array_column($modules, 'stages'));

    $foundationOperations = array_values(array_intersect($live['foundation']['operations'], $foreignOperations));
    $foundationStages = array_values(array_intersect($live['foundation']['stages'], $foreignStages));
    // The same detector over a foundation that leaked a topic stage: the foreign overlap must surface.
    $leaked = array_values(array_intersect([...$live['foundation']['stages'], $expected['topic']['stages'][0]], $foreignStages));

    expect(array_intersect($live['foundation']['operations'], $foreignOperations))->toBe([])
        ->and(array_intersect($live['foundation']['stages'], $foreignStages))->toBe([])
        ->and($live['foundation']['stages'])->toContain('forum.content-limits', 'forum.record-audit')
        ->and($live['topic']['operations'])->toBe([ForumPlugin::CREATE_TOPIC, ForumPlugin::ACCEPT_ANSWER])
        ->and($live['topic']['stages'])->toBe($expected['topic']['stages']);
    ConformanceProofControl::verify('tests/Integration/Composition/BootstrapAssemblyParityTest.php::rejects a forum contribution outside the fixed module list', 'bootstrap-assembly-fixed-modules/v1', [
        'foundation_foreign_operations' => $foundationOperations, 'foundation_foreign_stages' => $foundationStages,
        'foundation_stages' => $live['foundation']['stages'], 'topic_operations' => $live['topic']['operations'], 'topic_stages' => $live['topic']['stages'],
        'leaked_foreign_stages' => $leaked,
        'outcome' => $leaked === [] ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", $leaked),
    ]);
});

it('keeps forum facade ids and delegates registration to the fixed contributions', function (): void {
    expect(ForumPlugin::ID)->toBe('chatom.forum')
        ->and(ForumPlugin::TYPE)->toBe('forum_topic')
        ->and((new ForumPlugin)->manifest()->id)->toBe(ForumPlugin::ID)
        ->and((new ReflectionMethod(ForumPlugin::class, 'contribute'))->getDeclaringClass()->getName())->toBe(ForumPlugin::class);

    $registrar = new PluginRegistrar(ForumPlugin::ID);
    (new ForumPlugin)->contribute($registrar);
    $again = new PluginRegistrar(ForumPlugin::ID);
    ForumContributions::register($again, dirname(__DIR__, 3).'/packages/forum');

    expect(array_keys($registrar->declarations()))->toEqualCanonicalizing(array_keys($again->declarations()));

    $slots = [];

    foreach ($registrar->declarations() as $slot => $declarations) {
        expect(count($declarations))->toBe(count($again->declarations()[$slot]), $slot);
        $slots[$slot] = [count($declarations), count($again->declarations()[$slot])];
    }
    ConformanceProofControl::verify('tests/Integration/Composition/BootstrapAssemblyParityTest.php::keeps forum facade ids and delegates registration to the fixed contributions', 'bootstrap-assembly-facade/v1', [
        'id' => ForumPlugin::ID, 'type' => ForumPlugin::TYPE, 'manifest_id' => (new ForumPlugin)->manifest()->id,
        'register_declaring_class' => (new ReflectionMethod(ForumPlugin::class, 'contribute'))->getDeclaringClass()->getName(),
        'facade_slots' => array_keys($registrar->declarations()), 'contribution_slots' => array_keys($again->declarations()),
        'slot_counts' => $slots,
        'outcome' => array_values(array_map(static fn (array $pair): bool => $pair[0] === $pair[1], $slots)) === array_fill(0, count($slots), true) ? 'accepted' : 'rejected',
        'diagnostic' => '',
    ]);
});

it('rejects a second shared moderation authorize stage', function (): void {
    $proofObservations = [];

    try {
        ConformanceProofControl::observeException(fn () => (new PluginGraphCompiler)->compile([AssemblyDuplicateModerationPlugin::class]), $proofObservations, 'attempt-1')();
        $problems = [];
    } catch (InvalidPluginGraphException $exception) {
        $problems = $exception->problems();
    }

    expect(implode("\n", $problems))->toContain('PLUGIN_DUPLICATE_CONTRIBUTION stage forum.authorize-moderation');
    ConformanceProofControl::verifyExceptions('tests/Integration/Composition/BootstrapAssemblyParityTest.php::rejects a second shared moderation authorize stage', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

final class AssemblyDuplicateModerationPlugin implements ChatomExtension, ExtensionPlugin
{
    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('assembly.duplicate');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        ForumModerationContribution::register($registrar);
        ForumModerationContribution::register($registrar);
    }
}
