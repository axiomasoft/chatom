<?php

declare(strict_types=1);

// Design-only in-memory projection of delivered P05; product files stay unchanged.
$repo = dirname(__DIR__, 5);
require $repo.'/vendor/autoload.php';
$design = dirname(__DIR__);
spl_autoload_register(static function (string $class) use ($design): void {
    $relative = match (true) {
        str_starts_with($class, 'Chatom\\Schema\\') => 'core/src/'.substr($class, strlen('Chatom\\')),
        str_starts_with($class, 'Chatom\\Forum\\Internal\\Schema\\') => 'forum/src/'.substr($class, strlen('Chatom\\Forum\\')),
        default => null,
    };
    $file = $relative === null ? null : $design.'/code/packages/'.str_replace('\\', '/', $relative).'.php';
    if ($file !== null && is_file($file)) { require $file; }
}, prepend: true);

use Chatom\ChatomServiceProvider;
use Chatom\Configuration\Data\CompileContext;
use Chatom\Configuration\Internal\Services\CompiledSections;
use Chatom\Configuration\Internal\Services\DefinitionsCodec;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Internal\Services\SectionCompiler;
use Chatom\Forum\Internal\Schema\ForumSchemaComponent;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Internal\Components\CoreSchemaComponent;
use Chatom\Schema\Internal\Services\SchemaComponentInputs;
use Illuminate\Foundation\Application;

function check(bool $condition, string $name): void
{
    if (! $condition) { throw new LogicException($name); }
    echo $name.': PASS'.PHP_EOL;
}
function project(string $file, array $replacements): void
{
    $source = file_get_contents($file);
    foreach ($replacements as $from => $to) {
        if (! str_contains($source, $from)) { throw new LogicException('Projection anchor missing: '.$from); }
        $source = str_replace($from, $to, $source);
    }
    eval(substr($source, 5));
}
$base = $repo.'/packages/core/src/Configuration/Internal/Services/';
check((new ReflectionProperty(RuntimeDefinitions::class, 'schema'))->getType()->getName() === 'array', 'delivered config reference is array');
project($base.'RuntimeDefinitions.php', [
    'class RuntimeDefinitions' => 'class P07ProofRuntimeDefinitions',
    'public array $unsafePaths,' => 'public array $unsafePaths, public array $pipelines, public \\Chatom\\Schema\\Internal\\Data\\CompiledSchema $compiledSchema,',
]);
project($base.'ConfigurationCompiler.php', [
    'class ConfigurationCompiler' => 'class P07ProofConfigurationCompiler',
    'RuntimeDefinitions' => 'P07ProofRuntimeDefinitions',
    'CompileContext $context): P07ProofRuntimeDefinitions' => 'CompileContext $context, array $components = []): P07ProofRuntimeDefinitions',
    '$digest = self::digest([' => '$compiledSchema = $components === [] ? new \\Chatom\\Schema\\Internal\\Data\\CompiledSchema([], [], []) : (new \\Chatom\\Schema\\Internal\\Services\\SchemaCompiler)->compile($components, [new \\Chatom\\Schema\\Data\\SchemaSpace("default", true, $context->defaultConnection, "", \\Chatom\\Schema\\Enums\\IdStrategy::Uuid7, "chatom")], [$context->defaultConnection => "sqlite:proof"]); $digest = self::digest(["compiled_schema" => (new DefinitionsCodec)->encode($compiledSchema), "pipelines" => ["send" => ["P06-stage-fixture"]],',
    'unsafePaths: $sections->unsafePaths,' => 'unsafePaths: $sections->unsafePaths, pipelines: ["send" => ["P06-stage-fixture"]], compiledSchema: $compiledSchema,',
]);
project($base.'DefinitionsCache.php', [
    'class DefinitionsCache' => 'class P07ProofDefinitionsCache',
    'RuntimeDefinitions' => 'P07ProofRuntimeDefinitions',
    'FORMAT = 1' => 'FORMAT = 2',
    'CompileContext $context): string' => 'CompileContext $context, array $schemaInputs = []): string',
    "'context' => \$context->toArray()" => "'context' => \$context->toArray(), 'schema_components' => \$schemaInputs",
]);

use Chatom\Configuration\Internal\Services\P07ProofConfigurationCompiler as Compiler;
use Chatom\Configuration\Internal\Services\P07ProofDefinitionsCache as Cache;

$context = new CompileContext('testing', 'sqlite', ['sqlite'], Illuminate\Foundation\Auth\User::class, false);
$roots = ['chatom' => require $repo.'/packages/core/config/chatom.php'];
$sectionClasses = ChatomServiceProvider::CONFIG_SECTIONS;
$sections = array_map(static fn (string $class): object => new $class, $sectionClasses);
$compiled = (new SectionCompiler)->compile($sections, $roots, $context);
$codec = new DefinitionsCodec;
$app = new Application($repo);
$app->bind(ForumSchemaComponent::class, static fn (Application $app, array $parameters): ForumSchemaComponent => new ForumSchemaComponent($parameters['sections']->get(ForumSettings::class)->space));
$app->bind(RuntimeDefinitions::class, static function (): never { throw new LogicException('definitions recursion'); });
$forumSections = new CompiledSections([...$compiled->settings, ForumSettings::class => new ForumSettings('forum', null, 'forum', 'owner', ['flat'], 'flat')], $compiled->schema, $compiled->unsafePaths);
$forum = $app->makeWith(ForumSchemaComponent::class, ['sections' => $forumSections]);
check($forum->appliesTo(new SchemaSpace('forum', false, 'sqlite', '', IdStrategy::Uuid7, 'forum')), 'forum factory uses passed sections without definitions recursion');
$component = $app->makeWith(CoreSchemaComponent::class, ['sections' => $compiled]);
$components = [$codec->decode($codec->encode($component))];
$inputs = SchemaComponentInputs::fingerprintPayload($components, $codec);
$definitions = Compiler::build($compiled, $context, $components);
check($definitions->schema === $compiled->schema && $definitions->schema !== [] && $definitions->compiledSchema->components !== [], 'constructor keeps reference rows and typed DDL output');
check((new ReflectionMethod(Compiler::class, 'build'))->isStatic(), 'compile entrypoint retains static P05 shape');
$binding = static fn (): Chatom\Schema\Internal\Data\CompiledSchema => $definitions->compiledSchema;
check($binding() === $definitions->compiledSchema, 'CompiledSchema binding returns separate typed property');
check($codec->decode($codec->encode($definitions)) == $definitions, 'current codec preserves both outputs and pipeline fixture');
check(Compiler::build($compiled, $context, [])->compiledSchema->components === [], 'empty registry retains legacy compile with empty DDL output');

$dir = sys_get_temp_dir().'/chatom-p07-design-proof-'.bin2hex(random_bytes(6));
$cache = new Cache($dir.'/chatom.php');
$fingerprint = Cache::fingerprint($roots, $sectionClasses, $context, $inputs);
try {
    $cache->write($definitions, $fingerprint);
    $nextComponents = [$codec->decode($codec->encode($app->makeWith(CoreSchemaComponent::class, ['sections' => $compiled])))];
    $read = $cache->read(Cache::fingerprint($roots, $sectionClasses, $context, SchemaComponentInputs::fingerprintPayload($nextComponents, $codec)));
    check($read == $definitions && $read->schema === $compiled->schema && $read->pipelines === ['send' => ['P06-stage-fixture']], 'optimize to cold hydration preserves outputs and pipelines');
    check($cache->read(Cache::fingerprint($roots, $sectionClasses, $context, [])) === null, 'registration removal misses before hydration');
    $changed = $inputs; $changed[0]['sources'][CoreSchemaComponent::class] = str_repeat('0', 64);
    check($cache->read(Cache::fingerprint($roots, $sectionClasses, $context, $changed)) === null, 'changed source input misses cache');
    $a = SchemaComponentInputs::fingerprintPayload([$forum], $codec);
    $b = SchemaComponentInputs::fingerprintPayload([new ForumSchemaComponent('other')], $codec);
    check(Cache::fingerprint($roots, $sectionClasses, $context, $a) !== Cache::fingerprint($roots, $sectionClasses, $context, $b), 'materialized forum state changes fingerprint');
    $changedContext = new CompileContext('testing', 'other', ['other'], Illuminate\Foundation\Auth\User::class, false);
    check($cache->read(Cache::fingerprint($roots, $sectionClasses, $changedContext, $inputs)) === null, 'connection context changes fingerprint');
    $unsafeRejected = false;
    try { $codec->encode(new class($app) { public function __construct(public Application $app) {} }); } catch (LogicException) { $unsafeRejected = true; }
    check($unsafeRejected, 'Application graph rejected before cache lookup');
    $data = require $cache->path(); $data['format'] = 1;
    file_put_contents($cache->path(), '<?php return '.var_export($data, true).';');
    check($cache->read($fingerprint) === null, 'old format misses before decode');
} finally { $cache->clear(); }
echo 'Boundary: in-memory projection; full loader boot timing, static registry and real P06 pipeline suites remain execution acceptance.'.PHP_EOL;
