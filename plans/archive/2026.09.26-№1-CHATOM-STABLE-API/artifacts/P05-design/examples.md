# P05 — examples (готовые к вставке скелеты, before/after, worked examples)

Нормативное приложение к `research/P05-design.md`. `D=plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P05-design`.
Готовый проверенный код ядра — `$D/code/packages/core/src/Configuration/**` (копируется в `packages/core/src/Configuration/` как есть);
worked example ядра — `$D/facts/compiler-worked-example.php` → `.out` (host PHP 8.3, без Laravel; эталон вывода — ниже §P05.1-worked).
Имена — после P03/P04 (`Space`, `SpaceRegistry`, `ChatSpaceProvider`, `SpaceTransaction`, `chatom.spaces`, `chatom.nodes`, `chatom-forum`,
`chatom-voice-message`, `Chatom\Webhooks\…`). Если P04.4 переименовал тип иначе (механизм `D-P04-X*`), берётся фактическое имя из
`artifacts/P04/decisions-P04.md`; форма кода не меняется.

---

## §P05.1-files — новые файлы P05.1 (копия из `$D/code`)

| Путь в репозитории | Источник | Классификация |
|:--|:--|:--|
| `packages/core/src/Configuration/Contracts/ConfigSection.php` | `$D/code/…/Contracts/ConfigSection.php` | `#[Spi(kind: IMPLEMENT)]` |
| `packages/core/src/Configuration/Contracts/ConfigReader.php` | `$D/code/…/Contracts/ConfigReader.php` | `#[Spi(kind: CALL)]` |
| `packages/core/src/Configuration/Contracts/SettingsLookup.php` | `$D/code/…/Contracts/SettingsLookup.php` | `#[Spi(kind: CALL)]` |
| `packages/core/src/Configuration/Data/CompileContext.php` | `$D/code/…/Data/CompileContext.php` | `#[Spi(kind: CALL)]` |
| `packages/core/src/Configuration/Testing/ChatomConfig.php` | `$D/code/…/Testing/ChatomConfig.php` | `#[Api]` |
| `packages/core/src/Configuration/Internal/Services/{CompileJournal,JournalingConfigReader,SectionCompiler,CompiledSections,DefinitionsCodec,DefinitionsCache,DefinitionsLoader,SectionRegistrar,DefinitionsReset,RuntimeDefinitions}.php` | `$D/code/…/Internal/Services/*` | internal |
| `packages/core/src/Configuration/Internal/Console/{OptimizeDefinitionsCommand,ClearDefinitionsCommand}.php` | `$D/code/…/Internal/Console/*` | internal |
| `packages/core/src/Configuration/Internal/Sections/UnsafeSection.php`, `…/Internal/Settings/UnsafeSettings.php` | `$D/code/…` | internal |
| `scripts/generate-config-schema.php` | ниже §P05.1-schema | — |
| `tests/Unit/Configuration/{SectionCompilerTest,DefinitionsCodecTest,DefinitionsCacheTest}.php` | ниже §P05.1-tests | — |
| `tests/Feature/Configuration/{DefinitionsLoaderTest,OptimizeDefinitionsCommandTest,ChatomConfigTest}.php` | ниже §P05.1-tests | — |
| `tests/Arch/NoRuntimeConfigTest.php`, `tests/Arch/no-runtime-config-baseline.json`, `tests/Arch/fixtures/config/**` | ниже §P05.1-gate | — |

`MessagesSection`/`MessageLimits` из `$D/code` — **не** P05.1: это образец для P05.2 (копируется в P05.2).

## §P05.1-exception — `InvalidConfigurationException::fromProblems()` (добавить в класс P04.3)

Класс остаётся не-final (4 наследника, D-P04-07). Добавить свойство, фабрику и геттер; конструктор P04.3 не меняется:
```php
    /** @var list<string> */
    private array $problems = [];

    /**
     * One exception for a whole compilation: every "<key.path>: <problem>" line, sorted by path.
     *
     * @param  non-empty-list<string>  $problems
     */
    public static function fromProblems(array $problems): static
    {
        $count = count($problems);
        $e = new static(
            ErrorCode::InvalidConfiguration->value,
            ErrorCategory::Invalid,
            "Invalid chatom configuration ({$count} problem".($count === 1 ? '' : 's')."):\n- ".implode("\n- ", $problems),
            ['problems' => $count],
        );
        $e->problems = $problems;

        return $e;
    }

    /** @return list<string> */
    public function problems(): array
    {
        return $this->problems;
    }
```
Если конструктор P04.3 имеет другую сигнатуру (например, фабрики `::because()`), `fromProblems` вызывает тот же родительский
конструктор `ChatomException(errorCode, category, message, context)`, что и существующие фабрики класса — код/категория неизменны
(`invalid_configuration` / `Invalid`).

## §P05.1-worked — эталон `compiler-worked-example.out` (сверка: `php $D/facts/compiler-worked-example.php | diff - $D/facts/compiler-worked-example.out` → пусто)

Ключевые строки (полный файл — `$D/facts/compiler-worked-example.out`):
```text
## 2 every problem at once, sorted, with suggestions
Invalid chatom configuration (11 problems):
- chatom-forum.api_token: unknown key
- chatom-forum.forum_mode: must be one of [flat, flat_with_reply_refs], got "tree"
- chatom-forum.space: must name a dedicated space, not "default"
- chatom-forum.types.topic.slow_mode: must be between 0 and 3600, got -1
- chatom-forum.types.topic.slowmode: unknown key
- chatom.messages.max_content_bytes: must be an integer, got "big"
- chatom.messages.max_depth: must be between 1 and 64, got 65
- chatom.messages.max_nodes: must be between 1 and 100000, got 0
- chatom.route.middleware: must be a list of strings, got "api"
- chatom.route.prefx: unknown key (did you mean "prefix"?)
- chatom.webhooks: unknown key
## 4 unsafe in production without override: refused
Invalid chatom configuration (1 problem):
- chatom.messages.unsafe_unbounded: unsafe setting is not allowed in production (set chatom.unsafe.allow_in_production / CHATOM_ALLOW_UNSAFE=true to accept the risk)
## 6 cache round trip + fingerprint
round_trip_equal=true
var_export_scalar_only=true
fingerprint_order_independent=true value_sensitive=true env_sensitive=true
## 7 negative control: lossy object refused
definitions: Demo\Leaky::$cache is not a constructor parameter; the object cannot be cached.
```
Семантика, которую закрепляют тесты P05.1: все проблемы сразу и отсортированы; неизвестный ключ внутри `each`-карты ловится;
неизвестная ветка (`chatom.webhooks`) — одной строкой на верхнем неизвестном узле; значение ключей `*secret|password|token|key`
не печатается; строковые env-числа (`"2000"`) приводятся; `null` = значение по умолчанию; unsafe в production — ошибка без override.

## §P05.1-provider — `ChatomServiceProvider` (before → after)

`register()`:
```php
// before (P04 state)
$this->app->singleton(RuntimeDefinitions::class, static fn (): RuntimeDefinitions => ConfigurationCompiler::compile(
    config: config('chatom', []), providedFeatures: LegacyRegistration::providedFeatures($this->app)));
$this->app->singleton(SpaceRegistry::class, static fn (Application $app): SpaceRegistry => $app->make(RuntimeDefinitions::class)->spaces);
// … ChannelTypeRegistry / ExtensionRegistry / CapabilityRegistry singletons from ->channelTypes/->extensions/->capabilities

// after (P05.1)
public const CONFIG_SECTIONS = [UnsafeSection::class]; // P05.2 fills the core list (§P05.2-sections)

$this->mergeConfigFrom(__DIR__.'/../config/chatom.php', 'chatom');
SectionRegistrar::register($this->app, ...self::CONFIG_SECTIONS);
$this->app->singleton(RuntimeDefinitions::class, static fn (Application $app): RuntimeDefinitions => $app->make(DefinitionsLoader::class)->load());
$this->app->singleton(SpaceRegistry::class, static fn (Application $app): SpaceRegistry => $app->make(RuntimeDefinitions::class)->spaces);
$this->app->singleton(CapabilityRegistry::class, static fn (Application $app): CapabilityRegistry => $app->make(RuntimeDefinitions::class)->capabilities);
// ChannelTypeRegistry / ExtensionRegistry: until P05.2 keep the pre-P05 singletons reading the RuntimeDefinitions
// properties that P05.2 turns into settings (P05.1 keeps RuntimeDefinitions' old properties — see §P05.1-interim).
```
`boot()`:
```php
$this->app->make(RuntimeDefinitions::class); // unchanged: fail fast at boot on invalid config

if ($this->app->runningInConsole()) {
    $this->commands([/* existing …, */ OptimizeDefinitionsCommand::class, ClearDefinitionsCommand::class]);
    $this->optimizes(optimize: 'chatom:optimize', clear: 'chatom:clear', key: 'chatom');
}
```
`LegacyRegistration` (core `Plugins`) — новый метод для companions (P05.3):
```php
    /** @param class-string<\Chatom\Configuration\Contracts\ConfigSection> ...$sections */
    public static function configSections(Application $app, string ...$sections): void
    {
        SectionRegistrar::register($app, ...$sections);
    }
```

## §P05.1-interim — `RuntimeDefinitions` между P05.1 и P05.2

P05.1 копирует `RuntimeDefinitions` из `$D/code` **и** временно сохраняет прежние публичные свойства, которые читает код до P05.2
(`channelTypes`, `extensions`, `drivers`): конструктор получает их как дополнительные promoted-параметры (codec требует promoted),
`ConfigurationCompiler::build()` передаёт их из прежней логики `compile()`. P05.2 удаляет эти три параметра (типы становятся settings).
Итоговая сигнатура после P05.2 — ровно файл `$D/code/…/RuntimeDefinitions.php`.

`ConfigurationCompiler` (stage 2) — прежний класс превращается в:
```php
final class ConfigurationCompiler
{
    /** Build the registries from compiled settings. Throws InvalidConfigurationException (single problem, as before). */
    public static function build(CompiledSections $sections, CompileContext $context): RuntimeDefinitions
    {
        // P05.1: body = the pre-P05 compile() minus assertCoreKeys()/CORE_KEYS (closedness is SectionCompiler's job),
        //        minus self::defaultConnection() (use $context->defaultConnection), reading raw arrays from
        //        $sections->get(LegacyRawConfig::class)->config until P05.2 (see below).
        // P05.2: reads only typed settings: StorageSettings, SpaceProviders, ChannelTypeRegistry, ExtensionRegistry,
        //        PipelineSettings, DriverSettings; connection check via $context->connections.
    }
}
```
Переходная секция P05.1 (удаляется в P05.2) — чтобы P05.1 не трогал чтения, которые переписывает P05.2:
```php
/** @internal P05.1 → P05.2 bridge: consumes the whole `chatom` root so the closed-key check passes before typed core sections exist. */
final class LegacyRawSection implements ConfigSection
{
    public function key(): string { return 'chatom'; }
    public function settingsClass(): string { return LegacyRawConfig::class; }
    public function compile(ConfigReader $config): LegacyRawConfig
    {
        $raw = [];
        foreach (self::KEYS as $key) {
            $raw[$key] = $key === 'default_space' ? $config->nullableString($key) : $config->subtree($key);
        }
        return new LegacyRawConfig($raw);
    }
    /** Every top-level key of config/chatom.php after P04 except 'unsafe'. */
    private const KEYS = ['route', 'actors', 'table_names', 'models', 'ids', 'drivers', 'presence', 'pagination', 'spaces',
        'default_space', 'migrations', 'extra_data', 'messages', 'content_filters', 'pipeline', 'channel_types', 'nodes', 'idempotency', 'operations'];
}
final readonly class LegacyRawConfig { public function __construct(public array $config) {} }
```
`KEYS` сверяется с фактическим файлом: `grep -oE "^    '[a-z_]+' =>" packages/core/config/chatom.php` — каждый ключ кроме `unsafe` (его добавляет P05.1
вместе с `UnsafeSection`) должен быть в `KEYS`; расхождение → дописать ключ в `KEYS` (это не решение, а синхронизация с P04-состоянием).

## §P05.1-schema — `scripts/generate-config-schema.php` + контракт

Контракт на пакет: `packages/<pkg>/resources/contracts/config-schema.json` (детерминирован, `--check` в CI):
```json
{
    "$schema": "urn:chatom:config-schema:v1",
    "package": "core",
    "root": "chatom",
    "keys": [
        {"path": "chatom.messages.max_nodes", "type": "int", "default": 5000, "doc": "Maximum number of nodes …", "min": 1, "max": 100000},
        {"path": "chatom.messages.unsafe_unbounded", "type": "bool", "default": false, "doc": "Disable every message limit above …", "unsafe": true}
    ]
}
```
Скрипт (ядро алгоритма; запускается `$PHP84 php scripts/generate-config-schema.php [--check]`):
```php
<?php
declare(strict_types=1);
// Compiles every package's sections against its shipped config defaults (no Laravel app) and writes
// packages/<pkg>/resources/contracts/config-schema.json + the generated block of docs/reference/config-schema.md.
require __DIR__.'/../vendor/autoload.php';

use Chatom\Configuration\Data\CompileContext;
use Chatom\Configuration\Internal\Services\SectionCompiler;

$check = in_array('--check', $argv, true);
$root = dirname(__DIR__);
$sections = [];
$roots = [];
$ownerOfRoot = [];
foreach (glob($root.'/packages/*/composer.json') as $manifest) {
    $pkg = basename(dirname($manifest));
    $json = json_decode((string) file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
    foreach ($json['extra']['laravel']['providers'] ?? [] as $provider) {
        foreach (defined($provider.'::CONFIG_SECTIONS') ? constant($provider.'::CONFIG_SECTIONS') : [] as $class) {
            $sections[] = new $class;
        }
    }
    foreach (glob(dirname($manifest).'/config/*.php') as $file) {
        $roots[basename($file, '.php')] = require $file; // env() from illuminate/support returns the default when unset
        $ownerOfRoot[basename($file, '.php')] = $pkg;
    }
}
$context = new CompileContext('testing', 'sqlite', ['sqlite'], null, false, ['attachments']);
$schema = (new SectionCompiler)->compile($sections, $roots, $context)->schema;
// group by root → package; write JSON (JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES, trailing "\n");
// render markdown tables "| Key | Type | Default | Range / values | Purpose |" per package between
// <!-- config-schema:begin --> / <!-- config-schema:end --> in docs/reference/config-schema.md;
// --check: compare with files on disk, print "config-schema: stale <path>" per diff, exit 1 if any; otherwise print
// "config-schema: <N> packages OK (<sorted package slugs, comma-separated>)" and exit 0.
```
Правила: CI-ранний шаг `composer test:config-schema` = `php scripts/generate-config-schema.php --check` (добавить в `composer.json`
`scripts` и в `composer check`). Переменные окружения `CHATOM_*` при генерации не заданы (CI-шаг их не выставляет).
`docs/reference/config-schema.md`: всё ниже заголовка `## Core — config/chatom.php` до конца файла заменяется маркерами и
генерируемым блоком; вводный текст и правила (закрытые ключи, кэш, unsafe) — рукописные, над маркерами (P05.1 пишет правила
кэша/закрытых ключей, P05.4 — safety).

## §P05.1-tests — тесты ядра (Pest; unit — без контейнера, G-07)

`tests/Unit/Configuration/SectionCompilerTest.php` — переносит сценарии worked example в Pest-кейсы (секции-фикстуры
определяются в самом файле, как `Demo\*` в worked example): (1) valid → settings равны ожидаемым; (2) агрегирование — `problems()`
равен списку из 11 строк §P05.1-worked; (3) unsafe local → `unsafePaths` = `['chatom.messages.unsafe_unbounded']`; (4) production без
override → бросает, одна проблема; (5) production с `allowUnsafe` → компилирует; (6) дубль `settingsClass` → проблема
`… is produced by two sections`; (7) секция вернула не тот класс → проблема; (8) `each`: исключение `InvalidConfigurationException`
из callback → проблема по пути элемента.
`tests/Unit/Configuration/DefinitionsCodecTest.php` — round trip объекта с enum/вложенным объектом/картой; `Leaky` → `LogicException`
(текст из §P05.1-worked); closure внутри → `LogicException … cannot cache a value of type Closure`.
`tests/Unit/Configuration/DefinitionsCacheTest.php` (tmp-каталог `sys_get_temp_dir().'/chatom-cache-'.uniqid()`):
write → read(тот же fingerprint) `==` исходнику; read(другой fingerprint) → `null`; файл с `format` 0 → `null`; `clear()` удаляет;
fingerprint: порядок секций не влияет, значение/окружение влияют, closure → `LogicException`.
`tests/Feature/Configuration/DefinitionsLoaderTest.php`: (a) без кэша `RuntimeDefinitions` резолвится и `digest` стабилен;
(b) `artisan('chatom:optimize')->assertExitCode(0)` → файл `bootstrap/cache/chatom.php` есть; сброс
(`app(DefinitionsReset::class)->reset()`) и повторный resolve → объект `==` скомпилированному (hydrate path); (c) после
`ChatomConfig::set('chatom.unsafe.allow_in_production', true)` fingerprint меняется → кэш игнорируется (значение из live config);
(d) `artisan('chatom:clear')` удаляет файл; `afterEach` удаляет файл кэша всегда.
`tests/Feature/Configuration/OptimizeDefinitionsCommandTest.php`: невалидный config (`ChatomConfig` не используется —
`config()->set('chatom.unsafe.allow_in_production', 'maybe')` до вызова команды) → exit 1 и вывод содержит
`chatom.unsafe.allow_in_production: must be a boolean`; `optimize`-регистрация: `ServiceProvider::$optimizeCommands['chatom'] === 'chatom:optimize'`.
`tests/Feature/Configuration/ChatomConfigTest.php`: `ChatomConfig::set` меняет результат `app(UnsafeSettings::class)`;
невалидное значение → `InvalidConfigurationException` при следующем resolve.

## §P05.1-gate — `tests/Arch/NoRuntimeConfigTest.php`

Правила (nikic/php-parser, `packages/*/src/**/*.php`; нарушение = строка `<rel-path>:<line> <rule> <snippet>`):

| ID | Нарушение |
|:--|:--|
| C1 | вызов функции `config(...)` |
| C2 | статический вызов на `Illuminate\Support\Facades\Config` (любой метод) |
| C3 | `…['config']->…` (`$app['config']`, `$this->app['config']`) |
| C4 | `app('config')`, `->make('config')`, `App::make('config')`, `Container::getInstance()->make('config')` |
| C5 | параметр/свойство типа `Illuminate\Contracts\Config\Repository` или `Illuminate\Config\Repository` |

Разрешено (константа `ALLOWED`, с комментарием «почему»): метод `register()` любого класса-наследника `Illuminate\Support\ServiceProvider`;
файлы `packages/core/src/Configuration/Internal/Services/DefinitionsLoader.php` (единственный читатель raw config),
`packages/core/src/Configuration/Testing/ChatomConfig.php` (тестовая запись), `packages/core/src/Plugins/LegacyRegistration.php` (до PLAN3.P08).

```php
<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/**
 * Runtime code reads configuration only through compiled typed settings (research/02 §9). Baseline is shrink-only
 * until P05.3 empties it; then the baseline file and its update mode are deleted.
 */
function noRuntimeConfigViolations(string $root, array $allowed): array
{
    $parser = (new ParserFactory)->createForHostVersion();
    $finder = new NodeFinder;
    $out = [];
    foreach (glob($root.'/packages/*/src', GLOB_ONLYDIR) ?: [] as $src) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $rel = ltrim(substr($file->getPathname(), strlen($root)), '/');
            if (in_array($rel, $allowed, true)) {
                continue;
            }
            $ast = $parser->parse((string) file_get_contents($file->getPathname())) ?? [];
            (new PhpParser\NodeTraverser(new PhpParser\NodeVisitor\NameResolver))->traverse($ast);
            $allowedRanges = [];
            foreach ($finder->findInstanceOf($ast, Node\Stmt\Class_::class) as $class) {
                if ($class->extends !== null && is_a($class->extends->toString(), 'Illuminate\Support\ServiceProvider', true)) {
                    foreach ($class->getMethods() as $m) {
                        if ($m->name->toString() === 'register') {
                            $allowedRanges[] = [$m->getStartLine(), $m->getEndLine()];
                        }
                    }
                }
            }
            $inAllowed = static fn (Node $n): bool => array_filter($allowedRanges, static fn (array $r): bool => $n->getStartLine() >= $r[0] && $n->getEndLine() <= $r[1]) !== [];
            foreach ($finder->find($ast, static fn (Node $n): bool => true) as $n) {
                $rule = match (true) {
                    $n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name && strtolower($n->name->toString()) === 'config' => 'C1',
                    $n instanceof Node\Expr\StaticCall && $n->class instanceof Node\Name && $n->class->toString() === 'Illuminate\Support\Facades\Config' => 'C2',
                    $n instanceof Node\Expr\MethodCall && $n->var instanceof Node\Expr\ArrayDimFetch && $n->var->dim instanceof Node\Scalar\String_ && $n->var->dim->value === 'config' => 'C3',
                    ($n instanceof Node\Expr\FuncCall || $n instanceof Node\Expr\MethodCall || $n instanceof Node\Expr\StaticCall)
                        && ($n->args[0] ?? null) instanceof Node\Arg && $n->args[0]->value instanceof Node\Scalar\String_ && $n->args[0]->value->value === 'config'
                        && (($n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name && strtolower($n->name->toString()) === 'app')
                            || (! $n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Identifier && in_array($n->name->toString(), ['make', 'get'], true))) => 'C4',
                    ($n instanceof Node\Param || $n instanceof Node\Stmt\Property) && $n->type instanceof Node\Name
                        && in_array($n->type->toString(), ['Illuminate\Contracts\Config\Repository', 'Illuminate\Config\Repository'], true) => 'C5',
                    default => null,
                };
                if ($rule !== null && ! $inAllowed($n)) {
                    $out[] = sprintf('%s:%d %s', $rel, $n->getStartLine(), $rule);
                }
            }
        }
    }
    sort($out);

    return array_values(array_unique($out));
}

const NO_RUNTIME_CONFIG_ALLOWED = [
    'packages/core/src/Configuration/Internal/Services/DefinitionsLoader.php', // the single raw-config reader
    'packages/core/src/Configuration/Testing/ChatomConfig.php',                  // test-time writes
    'packages/core/src/Plugins/LegacyRegistration.php',                          // companion registration seam until PLAN3.P08
];

it('reads configuration only through compiled settings', function (): void {
    $baselineFile = __DIR__.'/no-runtime-config-baseline.json';
    $baseline = is_file($baselineFile) ? json_decode((string) file_get_contents($baselineFile), true) : [];
    $actual = noRuntimeConfigViolations(dirname(__DIR__, 2), NO_RUNTIME_CONFIG_ALLOWED);
    // Line numbers drift; the baseline is keyed by "<path> <rule>" with a count.
    $key = static fn (array $lines): array => array_count_values(array_map(static fn (string $l): string => preg_replace('/:\d+ /', ' ', $l), $lines));
    if (getenv('UPDATE_NO_RUNTIME_CONFIG_BASELINE') === '1') {
        $next = $key($actual);
        foreach ($next as $k => $n) {
            expect($n)->toBeLessThanOrEqual($baseline[$k] ?? 0, "baseline may only shrink: {$k}");
        }
        ksort($next);
        file_put_contents($baselineFile, json_encode($next, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    }
    $new = array_filter($key($actual), static fn (int $n, string $k): bool => $n > ($baseline[$k] ?? 0), ARRAY_FILTER_USE_BOTH);
    expect($new)->toBe([]);
});

it('detects every rule on the fixtures (negative control)', function (): void {
    $actual = noRuntimeConfigViolations(__DIR__.'/fixtures/config', []);
    expect(implode("\n", $actual)."\n")->toBe(file_get_contents(__DIR__.'/fixtures/config/expected.txt'));
});
```
Фикстуры `tests/Arch/fixtures/config/packages/demo/src/`:
```php
// Bad.php
namespace Demo;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Config;
final class Bad
{
    public function __construct(private Repository $config) {}                 // C5 (line 6)
    public function a(): mixed { return config('chatom.route.prefix'); }       // C1 (line 7)
    public function b(): mixed { return Config::get('chatom.route'); }         // C2 (line 8)
    public function c($app): mixed { return $app['config']->get('chatom'); }   // C3 (line 9)
    public function d(): mixed { return app('config')->get('chatom'); }        // C4 (line 10)
}
// GoodProvider.php — reads config inside register(): allowed
namespace Demo;
final class GoodProvider extends \Illuminate\Support\ServiceProvider
{
    public function register(): void { $x = config('chatom.route'); }
}
```
`expected.txt` (исполнитель генерирует прогоном и сверяет глазами с таблицей — 5 строк, по одной на правило C1–C5 в `Bad.php`,
`GoodProvider.php` отсутствует):
```text
packages/demo/src/Bad.php:10 C4
packages/demo/src/Bad.php:6 C5
packages/demo/src/Bad.php:7 C1
packages/demo/src/Bad.php:8 C2
packages/demo/src/Bad.php:9 C3
```
(Сортировка строковая — `:10` раньше `:6`; для C3 правило C1 не срабатывает, для C4 — только C4, т.к. `app('config')` —
`FuncCall app`.) Фикстуры исключаются из PHPStan/Pint/Rector так же, как `tests/Arch/fixtures/api` (D-P04-23).
Первичный baseline (однократно в P05.1): в тест добавлена ветка `if (getenv('SEED_NO_RUNTIME_CONFIG_BASELINE') === '1' && ! is_file($baselineFile)) {
file_put_contents($baselineFile, json_encode($key($actual), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n"); expect(true)->toBeTrue(); return; }`
перед проверкой; прогон `SEED_NO_RUNTIME_CONFIG_BASELINE=1 $PHP84 vendor/bin/pest tests/Arch/NoRuntimeConfigTest.php` создаёт файл.
P05.2 и P05.3 сужают его `UPDATE_NO_RUNTIME_CONFIG_BASELINE=1 …`; P05.3 удаляет файл, ветки seed/update и чтение baseline (строгий режим:
`expect($actual)->toBe([])`).

---

## §P05.2-sections — секции ядра (нормативная таблица; реализуются по образцу `MessagesSection`)

Все классы — `final`; секции `Chatom\Configuration\Internal\Sections\*`, settings — `final readonly`, все параметры конструктора
promoted (требование codec). Публичные settings (читаются companions) — `Chatom\Configuration\Data\*` + `#[Spi(kind: Spi::CALL, since: '1.0')]`;
остальные — `Chatom\Configuration\Internal\Settings\*`. Реестры `ChannelTypeRegistry`/`ExtensionRegistry` — settings своих секций (имена P03/P04).

| Секция (key) | Settings | Поля ← reader-вызов (key, default, диапазон) |
|:--|:--|:--|
| `RouteSection` (`chatom.route`) | `Internal\Settings\RouteSettings` | `prefix` ← `string('prefix', 'api/v1/chatom', pattern: '#^[A-Za-z0-9/_.-]+$#')`; `middleware` ← `stringList('middleware', ['api'])` |
| `ActorsSection` (`chatom.actors`) | `Internal\Settings\ActorSettings` | `providers` ← `classList('providers', [EloquentUserProvider::class], ActorProvider::class)`; `userModel` ← `nullableClassName('user_model', null, Model::class)` → при `null` = `$config->context()->userModelFallback` (если и он null — `fail('user_model', 'must be set when auth.providers.users.model is not')`); `defaultType` ← `string('default_type', 'user', pattern: '/^[a-z][a-z0-9_-]*$/')` (ключи — как в `config/chatom.php` после P04.2) |
| `StorageSection` (`chatom`, читает `table_names`, `models`) | `Data\StorageSettings` (public) | `tables` ← `stringMap('table_names', [...текущие значения])` + для каждого значения проверка SQL-идентификатора (`^[a-zA-Z_][a-zA-Z0-9_]*$`, ≤63) → `fail("table_names.{$k}", 'is not a valid SQL identifier (letters, digits, underscore; max 63)')`; `models` ← `stringMap('models', [...])` + для каждого значения `class_exists` и `is_a(…, Model::class, true)` → иначе `fail("models.{$k}", …)`; методы `table(string $key): string`, `model(string $entity): string` (нет ключа → `FrozenDefinitionException` с текстом прежнего `Space::table()`/`model()`) |
| `IdsSection` (`chatom.ids`) | `Data\IdStrategySettings` (public) | `strategies` ← `stringMap('strategies', [uuid7, ulid, bigint])` + `is_a(IdStrategy)` → `fail`; `default` ← `oneOf('default', 'uuid7', array_keys($strategies))` (порядок: сначала `strategies`) |
| `ExtraDataSection` (`chatom.extra_data`) | `Internal\Settings\ExtraDataSettings` | `enabled` ← `bool('enabled', true)` |
| `MigrationsSection` (`chatom.migrations`) | `Internal\Settings\MigrationSettings` | `path` ← `nullableString('path')` |
| `DriversSection` (`chatom.drivers`) | `Data\DriverSettings` (public) | `broadcast`,`storage`,`push`,`search` ← `string(<k>, 'null', pattern: '/^[a-z][a-z0-9_-]*$/')`; `presence` ← `string('presence', 'array', …)`; метод `for(string $type): string` (прежний `Config::driver`) |
| `PresenceSection` (`chatom.presence`) | `Internal\Settings\PresenceSettings` | `heartbeatTtl` ← `int('heartbeat_ttl', 30, 1, 3600)`; `typingTtl` ← `int('typing_ttl', 5, 1, 600)` |
| `PaginationSection` (`chatom.pagination`) | `Data\PaginationLimits` (public) | `defaultLimit` ← `int('default_limit', 50, 1, 1000)`; `maxLimit` ← `int('max_limit', 100, 1, 1000)`; если `defaultLimit > maxLimit` → `fail('default_limit', 'must not exceed max_limit')`; метод `clamp(?int $requested): int` = `min($requested ?? defaultLimit, maxLimit)` |
| `SpacesSection` (`chatom`, читает `spaces`, `default_space`) | `Internal\Settings\SpaceProviders` | `default` ← `className('default_space', DefaultChatSpace::class, ChatSpaceProvider::class)`; `providers` ← `classList('spaces', [], ChatSpaceProvider::class)` |
| `MessagesSection` (`chatom.messages`) | `Internal\Settings\MessageLimits` | файл `$D/code/…/MessagesSection.php` как есть |
| `ContentFiltersSection` (`chatom.content_filters`) | `Internal\Settings\ContentFilterSettings` | `blocklist` ← `stringList('blocklist', [])` |
| `PipelineSection` (`chatom.pipeline`) | `Internal\Settings\PipelineSettings` | `sendMessage` ← `classList('send_message', [...current list], MessagePipe::class)`; затем `SendMessagePipeline::assertMandatoryStages($list)` в `try` → `fail('send_message', $e->getMessage())` |
| `ChannelTypesSection` (`chatom`, читает `channel_types`) | `ChannelTypeRegistry` | `ChannelTypeRegistry::withPresets($config->each('channel_types', static fn (ConfigReader $t): ChannelTypeDefinition => ChannelTypeDefinition::fromReader($t)))` |
| `NodesSection` (`chatom`, читает `nodes`) | `ExtensionRegistry` | `ExtensionRegistry::withPresets($config->each('nodes', static fn (ConfigReader $n): ExtensionTypeDefinition => ExtensionTypeDefinition::fromReader($n)))`; пресеты ядра накладываются как в прежнем `fromConfig` (override заменяет пресет целиком) |
| `OperationsSection` (`chatom.operations`) | `Internal\Settings\OperationRecorders` | `signalRecorder` ← `className('signal_recorder', NullSignalRecorder::class, SignalRecorder::class)`; `auditRecorder` ← `className('audit_recorder', DatabaseAuditRecorder::class, AuditRecorder::class)` |
| `UnsafeSection` (`chatom.unsafe`) | `Internal\Settings\UnsafeSettings` | P05.1 (уже есть) |

**Правило «ключ — один сегмент».** Reader-методы принимают один сегмент ключа (`'max_nodes'`, не `'ids.default'`). Вложенная
ветка читается либо отдельной секцией со своим key (`chatom.ids`), либо `each()` (карта с ключами-данными). Одна секция — один settings-класс;
две секции могут иметь один и тот же key (например, `chatom`), если читают разные ключи.

**Правило «карты определений» (`channel_types`, `nodes`).** `ChannelTypeDefinition::fromReader(ConfigReader $r): self` и
`ExtensionTypeDefinition::fromReader(ConfigReader $r): self` — новые именованные конструкторы; каждое поле прежнего `fromArray()` читается
reader-методом того же типа (bool-поля — `bool(<k>, <прежний default>)`, `slow_mode_seconds` — `int(…, 0, 0, 86_400)`, перечислимые — `oneOf`
со значениями enum, FQCN — `nullableClassName` с прежним родителем, `grants` — `each('grants', fn (ConfigReader $g, string $role) => …)` с
проверкой `$role` ∈ `MemberRole` values через `fail` и значениями `stringList` ∈ `ChannelAction` values). Прежние проверки, которые бросали
исключение, становятся `$r->fail(<key>, <тот же текст>)`. `fromArray()` удаляется (единственный вызывающий — конфиг); пресеты ядра
(`ChannelTypePresets`, `ExtensionPresets`) строят определения конструктором. `Registry::withPresets(array $overrides): self` = пресеты,
поверх которых ключи overrides заменяют пресет целиком (прежняя семантика `fromConfig`).

**Реестры (codec).** `SpaceRegistry`, `CapabilityRegistry`, `ChannelTypeRegistry`, `ExtensionRegistry`, `Space`,
`ChannelTypeDefinition`, `ExtensionTypeDefinition`, `SpaceCapabilities`, `SpaceStorage` — все свойства становятся promoted-параметрами
конструктора (реестры: `__construct(private array $items)` вместо `register()`-мутаций; `register()` удаляется, сборка — в
`ConfigurationCompiler::build()`/`withPresets()`). Проверка: `DefinitionsCodecTest` кейс «все объекты `RuntimeDefinitions` тестового
приложения кодируются» (`encode(app(RuntimeDefinitions::class))` не бросает и round-trip `==`).

**`Space` без fallback на config.** Методы `table()`, `model()`, `idStrategyKey()`, `connectionName()`, `participantModel()`,
`settingValue()`: ветки «not frozen → config(...)» удаляются; `materialize(...)` получает все значения (defaults из `StorageSettings`,
`IdStrategySettings`, `$context->defaultConnection`, `ActorSettings->userModel`) — после build каждое пространство frozen.
`settingValue(string $key): mixed` → возвращает override пространства или `null`; вызывающие делают `?? <typed default>`:

| Вызов (после P03/P04) | После P05.2 |
|:--|:--|
| `NormalizeContent`: `(int) $space->settingValue('messages.max_length', 4000)` | `$max = (int) ($space->settingValue('messages.max_length') ?? $this->limits->maxLength)`; превышение — `! $this->limits->unbounded && mb_strlen(...) > $max` |
| `EnforceRateLimit`: `settingValue('slow_mode') ?? definition->slowModeSeconds` | без изменений (не config) + `definition()` берёт `ChannelTypeRegistry` из конструктора вместо `Config::channelTypes()` |
| attachments `settingValue('attachments.*')` | P05.3 |

**`ChatSpaceProvider::resolve(SettingsLookup $settings)`** (SPI; D-P05-06):
```php
abstract class ChatSpaceProvider
{
    private ?SettingsLookup $settings = null;

    abstract public function space(Space $space): Space;

    /** Called by the compiler; providers read typed settings through settings() inside space(). */
    public function resolve(SettingsLookup $settings): Space
    {
        $this->settings = $settings;

        return $this->space(new Space);
    }

    /** @throws \LogicException outside compilation */
    protected function settings(): SettingsLookup
    {
        return $this->settings ?? throw new \LogicException(static::class.'::settings() is only available while definitions compile.');
    }
    // fillMessage(), presentMessage(), pipes(), booted() — unchanged
}
```
`ConfigurationCompiler::build()`: `(new $class)->resolve($sections)`.

**Прочие точечные замены ядра (по `config-reads.tsv`, item P05.2):**

| Файл (после P03) | Было | Стало |
|:--|:--|:--|
| `Http/Internal/Contract/HistoryCursor::secret()` | `App::make('config')->get('app.key', '')`, fallback `'chatom-cursor'` | `'base64:'.base64_encode(App::make('encrypter')->getKey())` (тот же HMAC-ключ для стандартных `base64:`-ключей; без ключа — `MissingAppKeyException` Laravel, fallback удалён) |
| `Spaces/SpaceTransaction::assertDeclared()` | `config('database.connections')` | `try { DB::connection($name); } catch (\InvalidArgumentException) { throw new UnknownSpaceConnectionException(…same message…); }` |
| `Spaces/SpaceTransaction::assertSame()` | `?? (string) config('database.default')` | `?? DB::getDefaultConnection()` |
| `ConfigurationCompiler::defaultConnection()` | `config('database.default')` | `$context->defaultConnection` (пусто → `InvalidConfigurationException` с прежним текстом) |
| `Schema/IdStrategyResolver` (singleton) | `config('chatom.ids.*')` | конструктор `IdStrategySettings $ids`; биндинг — `bind` (не singleton, D-P05-12) |
| `Schema/Internal/Services/ChatomSchema::extraData()` (static) | `config('chatom.extra_data.enabled')` | `Container::getInstance()->make(ExtraDataSettings::class)->enabled` (static-контекст схемы; P07 заменит `SpaceSchema`) |
| `Support/Models/Concerns/HasChatomKey` | `Config::idStrategy()`, `Config::model($e)` | `static::chatomSettings(IdStrategySettings::class)->default`, `static::chatomSettings(StorageSettings::class)->model($e)`; хелпер `protected static function chatomSettings(string $class): object { return Container::getInstance()->make($class); }` |
| модели ядра `getTable()`/связи (`Channel`, `Member`, `Message`, `Reaction`, `Pin`, `Mention`, `OperationReceipt`, `Outbox`) | `Config::table('x')`, `Config::model('x')` | `static::chatomSettings(StorageSettings::class)->table('x')` / `->model('x')` |
| сервисы/репозитории/пайпы/контроллеры (`PinService`, `MessageService`, `MentionService`, `ChannelController`, `Eloquent*Repository`, `EloquentRecoveryReader`, `PaginationQuery`) | `Config::paginationDefault()/paginationMax()` | конструктор `PaginationLimits $pagination` → `$this->pagination->defaultLimit`/`maxLimit`; статический `PaginationQuery` — `Container::getInstance()->make(PaginationLimits::class)` |
| `DocumentValidator` | `Config::messagesMax*()` + ветки `0 disables` | конструктор `MessageLimits $limits`; `if ($this->limits->exceedsNodes($n))` и т.д.; ветки `=== 0` удалить |
| `SendMessageRequest`, `EditMessageRequest` | `Config::messagesMaxContentBytes()` | `$limits = $this->container->make(MessageLimits::class)`; правило `max` добавляется только если `! $limits->unbounded` |
| `TypingService`, `PresenceService` | `Config::presenceTtl()` | конструктор `PresenceSettings $presence` |
| `ApplyContentFilters` | `config('chatom.content_filters.blocklist', [])` | конструктор `ContentFilterSettings $filters` |
| `SendMessagePipeline` | `Config::pipeline('send_message')` | конструктор `PipelineSettings $pipeline` → `$pipeline->sendMessage` |
| `SenderAuthorization`, `EnforceRateLimit` | `ChannelTypeDefinition::fromArray(Config::channelTypes()[$t] ?? [])` | `$this->channelTypes->get($t)` (реестр уже содержит пресеты + overrides; неизвестный тип → прежнее исключение реестра) |
| `ChatomServiceProvider` `SignalRecorder`/`AuditRecorder` | `$app->make('config')->get('chatom.operations.*')` | `$app->make($app->make(OperationRecorders::class)->signalRecorder)` |
| `ChatManager` | `Config::driver($type)` | конструктор `DriverSettings $drivers` (+ `scoped`, P05.5) |
| `SpaceMigrationGenerator`, `MakeExtensionCommand` | `config('chatom.migrations.path') ?? database_path('migrations')` | `$this->migrations->path ?? database_path('migrations')` (`MigrationSettings`) |
| `MakeSpaceCommand`, `InstallCommand` | `config('chatom.ids.default', 'uuid7')` | `IdStrategySettings->default` (handle-инъекция) |
| `Internal/Console/PruneCommand` | `WebhooksConfig::retentionDays()` (после P02) | P05.3 (`WebhookDeliveryPolicy->retentionDays`) |
| `Spaces/SpaceRegistry` (`config('chatom', [])` :43) | lazy compile | удалить путь; реестр строится только в `build()` |
| `Actors`/`ScopeRehydrator`/`ResolveChatomUser`/`AuthActorProvider` (если после P04.2 остались чтения `chatom.actors.*`/`auth.providers.users.model`) | `config(...)` | `ActorSettings` (конструктор) |
| `Configuration/Config.php` (бывш. `Support\Config`) | статические геттеры | P05.2: вызовов из `packages/core/src` не остаётся, неиспользуемые геттеры удаляются; файл удаляет P05.3 (последние вызывающие — companions); манифест `php-api.json` перегенерируется |

**`config/chatom.php` (before → after, P05.2):**
- удалить секцию `idempotency` (мёртвый ключ, D-P05-09) и комментарий; убрать из docs (`docs/concepts/channels-and-messages.md:177` —
  фраза «`idempotency.ttl` does not free the key» удаляется; `ExtensionActionReviewFixesTest`/`OperationReceiptRetentionTest`/
  `OperationFingerprintVersionTest` — строки `ChatomConfig::set('chatom.idempotency…')` удалить: они доказывали, что ключ ни на что не влияет;
  в `ExtensionActionReviewFixesTest` удалить кейс «warns once when store is non-shared» только если он проверяет лишь ключ config — сверить
  текст теста с `packages/*/src` (`git grep -n "idempotency" packages/*/src` → пусто подтверждает)).
- `messages`: комментарий «0 disables» → «ranges and `unsafe_unbounded` — see docs/reference/config-schema.md»; добавить
  `'unsafe_unbounded' => false,`.
- добавить в конец:
```php
    /*
    | Unsafe settings (e.g. messages.unsafe_unbounded) fail at boot in production unless this is true.
    */
    'unsafe' => [
        'allow_in_production' => env('CHATOM_ALLOW_UNSAFE', false),
    ],
```

---

## §P05.3-companions — секции companions

| Пакет / key | Секция (`Chatom\<Pkg>\Internal\Sections\*`) | Settings (`Chatom\<Pkg>\Internal\Settings\*`) | Поля ← reader |
|:--|:--|:--|:--|
| webhooks / `chatom-webhooks` | `WebhooksSection` | `WebhookDeliveryPolicy` | `enabled` ← `bool('enabled', true)`; `timeout` ← `int('timeout', 10, 1, 120)`; `leaseSeconds` ← `int('lease_seconds', 40, 2, 3600)` + `if (lease <= timeout) fail('lease_seconds', 'must be greater than timeout')`; `maxAttempts` ← `int('max_attempts', 5, 1, 100)`; `backoff` ← `intList('backoff', [10, 30, 60, 300], 1, 86_400)`; `disableAfterFailures` ← `int('disable_after_failures', 10, 1, 1000)`; `retentionDays` ← `int('retention_days', 30, 1, 3650)`; `replayWindowSeconds` ← `int('replay_window_seconds', 300, 1, 3600)`; `rotationWindowSeconds` ← `int('rotation_window_seconds', 86_400, 60, 2_592_000)`; `maxRedirects` ← `int('max_redirects', 3, 0, 10)`; `maxBodyBytes` ← `int('max_body_bytes', 262_144, 1024, 16_777_216)`; метод `backoffFor(int $attempt): int` = тело прежнего `Config::webhookBackoff` без ветки `[] → 0` |
| webhooks / `chatom-webhooks` (второй settings — вторая секция с тем же key не допускается) | `WebhookStorageSection` (key `chatom-webhooks`, читает `table_names`, `models`) | `WebhookStorage` | `tables` ← `stringMap('table_names', [...])`, `models` ← `stringMap('models', [...])` + `is_a(Model)`; методы `table()`, `model()` |
| attachments / `chatom-attachments` | `AttachmentsSection` | `AttachmentSettings` | `disk` ← `nullableString('disk')`; `allowedTypes` ← `stringList('allowed_types', [], AttachmentType values)`; `maxSize` ← `intMap('max_size', ['default' => 26_214_400], 1, 10_737_418_240, allowedKeys: ['default', ...AttachmentType values])` + нет `default` → `fail('max_size.default', 'is required')`; `unbounded` ← `unsafeBool('unsafe_unbounded')`; storage: `tables`/`models` ← `stringMap('table_names')`/`stringMap('models')` (второй settings `AttachmentStorage` через `AttachmentStorageSection`, как webhooks) |
| forum / `chatom-forum` | `ForumSection` | `ForumSettings` | `space` ← `string('space', 'forum', pattern: '/^[a-z][a-z0-9_]*$/')` + `=== 'default'` → `fail('space', 'must name a dedicated space, not "default"')` (заменяет фабрику `ForumSpaceMisconfiguredException::sharesDefaultSpace()` — она удаляется; класс остаётся ради runtime-фабрики `sharedCompanionTable()`); `connection` ← `nullableString('connection')` + если не null и `! in_array($v, $config->context()->connections)` → `fail`; `channelType` ← `string('channel_type', 'forum_topic')`; `creatorRole` ← `oneOf('creator_role', 'member', MemberRole values)`; `forumModes` ← `stringList('forum_modes', ['flat', 'flat_with_reply_refs'], ['flat', 'flat_with_reply_refs'])`; `forumMode` ← `oneOf('forum_mode', 'flat', $forumModes)`; `moderation` — вложенная карта → вторая секция `ForumModerationSection` (key `chatom-forum.moderation`) → `ForumModerationSettings{defaultTrustLevel ← int('default_trust_level', 100, 0, 1000), newMemberTrustLevel ← nullableInt('new_member_trust_level', null, 0, 1000)}` и третья `ForumContentLimitsSection` (key `chatom-forum.moderation.content_limits`) → `ForumContentLimits{belowTrustLevel ← int('below_trust_level', 10, 0, 1000), maxLinks ← nullableInt('max_links', null, 0, 1000), maxMentions ← nullableInt('max_mentions', null, 0, 1000)}` (`null` = проверка выключена: moderation-policy, не safety-лимит — строка в таблице §3.5 досье) |
| voice-message / `chatom-voice-message` | `VoiceProbeSection` (key `chatom-voice-message.probe`) + `VoiceWaveformSection` (key `chatom-voice-message.waveform`) | `VoiceProbeSettings{timeoutSeconds ← float('timeout_seconds', 15.0, 0.05, 15.0)}`, `VoiceWaveformSettings{peaks ← int('peaks', 64, 1, 1024), maxSeconds ← int('max_seconds', 300, 1, FfprobeAttachmentProbe::MAX_WAVEFORM_SECONDS)}` |

Регистрация в провайдере companion (`register()`):
```php
public const CONFIG_SECTIONS = [WebhooksSection::class, WebhookStorageSection::class];

public function register(): void
{
    $this->mergeConfigFrom(__DIR__.'/../config/chatom-webhooks.php', 'chatom-webhooks');
    LegacyRegistration::configSections($this->app, ...self::CONFIG_SECTIONS);
    // … existing registrations
}
```
Замены чтений companions (по `config-reads.tsv`, item P05.3): `WebhooksConfig::*`/`AttachmentsConfig::*` (P02) → инъекция settings;
классы `Chatom\Webhooks\WebhooksConfig`, `Chatom\Attachments\AttachmentsConfig` удаляются. Модели companions — `chatomSettings(WebhookStorage::class)->table(...)`.
forum: 30+ `config('chatom-forum.space', 'forum')` → `ForumSettings->space` (инъекция в сервисы/репозитории/слушатели;
в моделях/трейтах — `static::chatomSettings(ForumSettings::class)->space`); `ForumSpaceProvider::space()`:
```php
public function space(Space $space): Space
{
    $forum = $this->settings()->get(ForumSettings::class);
    $ids = $this->settings()->get(IdStrategySettings::class);
    $space = $space->id($forum->space)->channelType($forum->channelType)->idStrategy($ids->default)
        ->tables([/* "{$forum->space}_channels", … as before */])->models([/* as before */])->features([/* as before */]);

    return $forum->connection === null ? $space : $space->connection($forum->connection);
}
```
attachments: `$space->settingValue('attachments.max_size') ?? $this->settings->maxSize` и `…allowed_types`; ветки `0 = unbounded` →
`$this->settings->unbounded`; `UploadAttachmentRequest` — правило `max` только если `! unbounded`; `SweepAttachmentsCommand`/`AttachmentService`
драйвер: `$space->driverOverride('storage') ?? $this->drivers->storage` (`DriverSettings`, public).
search: `SearchService` — `$this->pagination->clamp($limit)` (`PaginationLimits`, public). poll: `PollExtension` модель —
`chatomSettings(StorageSettings::class)->model('message')`. presence/search/attachments провайдеры (`LegacyRegistration::defaultDriver`) —
без изменений (register()).

**`config-schema.json`** генерируется для webhooks, attachments, forum, voice-message (`php scripts/generate-config-schema.php`).
**Publish-теги конфигов** (G-04, `chatom-<pkg>-config`): webhooks, attachments, forum, voice-message — `publishes([config => configPath('chatom-<pkg>.php')], 'chatom-<pkg>-config')` в `boot()` под `runningInConsole()`.

---

## §P05.4-safety — safe defaults, production guard

`tests/Arch/SafeDefaultsTest.php` — гейт над сгенерированными `packages/*/resources/contracts/config-schema.json`:
```php
<?php

declare(strict_types=1);

/** Numeric settings are bounded; the only way to lift a safety limit is an explicit unsafe flag. */
function unsafeDefaultsViolations(array $schemaFiles, array $nullableToggles, array $zeroIsStrictest = []): array
{
    $out = [];
    foreach ($schemaFiles as $file) {
        foreach (json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)['keys'] as $key) {
            $type = $key['type'];
            if (in_array($type, ['int', 'float', '?int', 'list<int>'], true) && (! isset($key['min'], $key['max']) || $key['max'] < $key['min'])) {
                $out[] = "{$key['path']}: numeric setting without a [min, max] range";
            }
            if (in_array($type, ['int', 'float', 'list<int>'], true) && isset($key['min']) && $key['min'] <= 0 && str_contains($key['path'], 'max_') && ! in_array($key['path'], $zeroIsStrictest, true)) {
                $out[] = "{$key['path']}: a max_* limit must not accept 0";
            }
            if ($type === '?int' && ! in_array($key['path'], $nullableToggles, true)) {
                $out[] = "{$key['path']}: nullable number is not a declared policy toggle";
            }
            if ($type === 'bool' && str_contains($key['path'], 'unsafe') && empty($key['unsafe']) && ! str_ends_with($key['path'], 'unsafe.allow_in_production')) {
                $out[] = "{$key['path']}: unsafe_* flag must be read with unsafeBool()";
            }
            if (! empty($key['unsafe']) && ($key['default'] ?? null) !== false) {
                $out[] = "{$key['path']}: unsafe flag must default to false";
            }
        }
    }
    sort($out);

    return $out;
}

const NULLABLE_TOGGLES = [ // moderation policy, not safety limits (research/P05-design.md §3.5)
    'chatom-forum.moderation.new_member_trust_level',
    'chatom-forum.moderation.content_limits.max_links',
    'chatom-forum.moderation.content_limits.max_mentions',
];

const ZERO_IS_STRICTEST = [ // 0 is the most restrictive value, not "off"
    'chatom-webhooks.max_redirects',
];

it('keeps every numeric setting bounded', function (): void {
    expect(unsafeDefaultsViolations(glob(dirname(__DIR__, 2).'/packages/*/resources/contracts/config-schema.json'), NULLABLE_TOGGLES, ZERO_IS_STRICTEST))->toBe([]);
});

it('detects each violation class (negative control)', function (): void {
    expect(unsafeDefaultsViolations([__DIR__.'/fixtures/safety/config-schema.json'], []))->toBe([
        'demo.a.max_items: a max_* limit must not accept 0',
        'demo.b.count: numeric setting without a [min, max] range',
        'demo.c.max_links: nullable number is not a declared policy toggle',
        'demo.d.unsafe_off: unsafe_* flag must be read with unsafeBool()',
        'demo.e.unsafe_unbounded: unsafe flag must default to false',
    ]);
});
```
Фикстура `tests/Arch/fixtures/safety/config-schema.json`:
```json
{"$schema": "urn:chatom:config-schema:v1", "package": "demo", "root": "demo", "keys": [
  {"path": "demo.a.max_items", "type": "int", "default": 10, "min": 0, "max": 100},
  {"path": "demo.b.count", "type": "int", "default": 1},
  {"path": "demo.c.max_links", "type": "?int", "default": null, "min": 0, "max": 10},
  {"path": "demo.d.unsafe_off", "type": "bool", "default": false},
  {"path": "demo.e.unsafe_unbounded", "type": "bool", "default": true, "unsafe": true}
]}
```
Production e2e (`tests/Feature/Configuration/ProductionGuardTest.php`, Testbench): `defineEnvironment` → `$app['env'] = 'production'`
(`$app->detectEnvironment(fn () => 'production')`) и `chatom.messages.unsafe_unbounded = true`:
(1) без override — resolve `RuntimeDefinitions` бросает `InvalidConfigurationException`, `problems()` содержит
`chatom.messages.unsafe_unbounded: unsafe setting is not allowed in production …`; (2) с `chatom.unsafe.allow_in_production = true` —
компилируется, `app(RuntimeDefinitions::class)->unsafePaths === ['chatom.messages.unsafe_unbounded']`; (3) `local` — компилируется.
Переопределения лимитов пространством (`Space::setting()`): `ConfigurationCompiler::build()` проверяет ключи настроек каждого пространства
по тем же диапазонам и собирает проблемы в один `InvalidConfigurationException::fromProblems()` (путь `spaces.<id>.settings.<key>`):
ядро проверяет только свои ключи: `messages.max_length` — int 1..100000, `slow_mode` — int 0..86400 (0 = без slow mode: политика,
не safety-лимит). Ключи `attachments.*` ядро не знает (архитектура §1.1): их проверяет attachments при чтении override —
`AttachmentSettings::maxSizeFor(?array $override, string $type): ?int` и `allowedTypesFor(?array $override): list<string>` (P05.3) бросают
`InvalidConfigurationException::fromProblems(["spaces.<id>.settings.attachments.max_size.<type>: must be between 1 and 10737418240, got 0"])`
на значении вне диапазона; `null` возвращается только при `unbounded` (unsafe).
Тест — `ProductionGuardTest` (5): пространство-фикстура с `setting('messages.max_length', 0)` → проблема
`spaces.<id>.settings.messages.max_length: must be between 1 and 100000, got 0`.
Doctor: `ConfigurationDiagnostics` добавляет находку `CFG-UNSAFE-001` (severity `warning`) на каждый путь `unsafePaths` —
формат находки — как у существующих `CAP-*` находок в том же классе; тест в `tests/Feature/Configuration/ProductionGuardTest.php` (4).

## §P05.5-lifecycle — биндинги, static state, leakage, кэш-комбинации

Правила биндингов (нормативно, `docs/architecture/lifecycle.md` — новый раздел; тест — `tests/Arch/ContainerLifecycleTest.php`):

| Вид | Когда | Запрещено в конструкторе |
|:--|:--|:--|
| `singleton` | неизменяемые после построения объекты: `RuntimeDefinitions`, реестры из него, `EventFamilyRegistry`, `ProjectionRepairRegistry`, `Signals`, `Audits`, `SignalRecorder`, `AuditRecorder` | `Illuminate\Http\Request`, `Illuminate\Contracts\Config\Repository`, `Illuminate\Contracts\Container\Container`/`Application`, `Illuminate\Contracts\Auth\Guard`/`Factory`, `Illuminate\Session\*` |
| `scoped` | объекты с кэшем на жизненный цикл: `ChatManager` (кэш драйверов), `Chatom` (транзитивные зависимости) | то же |
| `bind` | settings-объекты (из `RuntimeDefinitions`), репозитории, `IdStrategyResolver`, контракты драйверов, `DefinitionsLoader`, `SpaceDefinitions`, `SpaceTransactions`, `Authorizer`, `ChannelPolicies` | — |

`ChatManager`: `singleton` → `scoped`; конструктор `Container $container` допустим только для `scoped` (драйверы резолвятся на
жизненный цикл) — правило теста: singleton-классы не принимают перечисленные типы; `scoped` — исключение для `Container`.
`EventFamilyRegistry`: static `$byWire`/`$byFamily` → `final readonly class` с конструктором `(array $families)` и instance-методами
(`all()`, `findWire()`, `requireWire()`, `findFamily()`), строится один раз в singleton-фабрике из прежней статической таблицы;
вызовы `EventFamilyRegistry::x()` → instance; stateless `withDefaults()` строит прежнюю таблицу. Static API `EventEnvelope::wrap()` сохраняется и резолвит registry на границе вызова. Гейт static state в `ContainerLifecycleTest`:
`packages/*/src` не содержит `static` свойств, кроме `const` (`git grep -nE "^\s*(private|protected|public)?\s*static\s+(?!function)"` → пусто;
реализация — nikic/php-parser `Stmt\Property` с `isStatic()`); негативный контроль — фикстура со static свойством.

`ContainerLifecycleTest` (Testbench, все провайдеры): перебирает `app()->getBindings()` для `Chatom\*`, берёт `shared` биндинги
(singleton/scoped), для singleton — reflection конструктора конкретного класса (фабрика-closure: резолвить и брать класс инстанса) и
проверяет запрещённые типы; негативный контроль — тестовый провайдер-фикстура, регистрирующий singleton с `Request` в конструкторе → тест
функции проверки возвращает нарушение.

Код `tests/Arch/ContainerLifecycleTest.php` (ядро):
```php
<?php

declare(strict_types=1);

use PhpParser\Node\Stmt\Property;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

const LIFECYCLE_FORBIDDEN = [
    Illuminate\Http\Request::class,
    Illuminate\Contracts\Config\Repository::class,
    Illuminate\Config\Repository::class,
    Illuminate\Contracts\Container\Container::class,
    Illuminate\Contracts\Foundation\Application::class,
    Illuminate\Foundation\Application::class,
    Illuminate\Container\Container::class,
    Illuminate\Contracts\Auth\Guard::class,
    Illuminate\Contracts\Auth\Factory::class,
    Illuminate\Contracts\Session\Session::class,
];

/** @return list<string> "<abstract>: <class>::__construct(<param>) captures <type>" for app-lifetime singletons */
function singletonCaptures(Illuminate\Foundation\Application $app): array
{
    $out = [];
    $scoped = (fn (): array => $this->scopedInstances)->call($app); // Container::$scopedInstances (protected)
    foreach ($app->getBindings() as $abstract => $binding) {
        if (! $binding['shared'] || in_array($abstract, $scoped, true) || ! (str_starts_with($abstract, 'Chatom\\') || $abstract === 'chatom')) {
            continue;
        }
        $class = get_class($app->make($abstract));
        foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $p) {
            $type = $p->getType();
            $names = $type instanceof ReflectionNamedType ? [$type->getName()] : array_map(static fn ($t) => $t->getName(), $type?->getTypes() ?? []);
            foreach ($names as $name) {
                foreach (LIFECYCLE_FORBIDDEN as $forbidden) {
                    if (is_a($name, $forbidden, true) || is_a($forbidden, $name, true) && $name !== 'object') {
                        $out[] = "{$abstract}: {$class}::__construct(\${$p->getName()}) captures {$name}";
                    }
                }
            }
        }
    }
    sort($out);

    return array_values(array_unique($out));
}

/** @return list<string> "<rel>:<line> static $<name>" */
function staticProperties(string $root): array
{
    $parser = (new ParserFactory)->createForHostVersion();
    $out = [];
    foreach (glob($root.'/packages/*/src', GLOB_ONLYDIR) ?: [] as $src) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->getExtension() !== 'php') {
                continue;
            }
            foreach ((new NodeFinder)->findInstanceOf($parser->parse((string) file_get_contents($f->getPathname())) ?? [], Property::class) as $prop) {
                if ($prop->isStatic()) {
                    $out[] = ltrim(substr($f->getPathname(), strlen($root)), '/').':'.$prop->getStartLine().' static $'.$prop->props[0]->name->toString();
                }
            }
        }
    }
    sort($out);

    return $out;
}

it('keeps request, config and container out of singletons', function (): void {
    expect(singletonCaptures($this->app))->toBe([]);
});

it('has no static state in package code', function (): void {
    expect(staticProperties(dirname(__DIR__, 2)))->toBe([]);
});

it('detects a captured request and a static property (negative control)', function (): void {
    $this->app->singleton(Chatom\Tests\Fixtures\Lifecycle\CapturesRequest::class);
    expect(singletonCaptures($this->app))->toContain(
        'Chatom\Tests\Fixtures\Lifecycle\CapturesRequest: Chatom\Tests\Fixtures\Lifecycle\CapturesRequest::__construct($request) captures Illuminate\Http\Request',
    );
    expect(staticProperties(__DIR__.'/fixtures/lifecycle'))->toBe(['packages/demo/src/Memo.php:7 static $cache']);
});
```
Фикстуры: `tests/Fixtures/Lifecycle/CapturesRequest.php` (`final class CapturesRequest { public function __construct(public Illuminate\Http\Request $request) {} }`,
автозагрузка — `autoload-dev` `Chatom\Tests\` уже покрывает `tests/`); `tests/Arch/fixtures/lifecycle/packages/demo/src/Memo.php`:
```php
<?php

declare(strict_types=1);

final class Memo
{
    private static array $cache = [];
}
```
(свойство на строке 7). `Container::$scopedInstances` — protected-свойство фреймворка (12.x/13.x); если чтение падает `Undefined property` —
стоп и эскалация с версией фреймворка (публичного API «is scoped» нет).

Код ядра `tests/Feature/Lifecycle/QueueLifecycleTest.php`:
```php
<?php

declare(strict_types=1);

use Chatom\ChatManager;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Schema;

final class RecordContextJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    /** @var list<array{manager: ChatManager, definitions: RuntimeDefinitions}> objects kept alive so identities are comparable */
    public static array $seen = [];

    public function handle(): void
    {
        self::$seen[] = ['manager' => app(ChatManager::class), 'definitions' => app(RuntimeDefinitions::class)];
    }
}

beforeEach(function (): void {
    $this->loadLaravelMigrations();               // Laravel skeleton migrations incl. `jobs` (http-01 §5)
    expect(Schema::hasTable('jobs'))->toBeTrue(); // VERIFY-AT-EXEC (research/P05-design.md §3.9)
    config(['queue.default' => 'database']);      // framework key, not chatom: plain config() is fine in tests
    RecordContextJob::$seen = [];
});

it('gives each job fresh scoped services and the same definitions', function (): void {
    RecordContextJob::dispatch();
    RecordContextJob::dispatch();

    $this->artisan('queue:work', ['--stop-when-empty' => true, '--max-jobs' => 2, '--sleep' => 0])->assertExitCode(0);

    expect(RecordContextJob::$seen)->toHaveCount(2)
        ->and(RecordContextJob::$seen[0]['manager'] !== RecordContextJob::$seen[1]['manager'])->toBeTrue()
        ->and(RecordContextJob::$seen[0]['definitions'] === RecordContextJob::$seen[1]['definitions'])->toBeTrue();
});
```
(`static $seen` — в тестовом файле, вне `packages/*/src`: гейт static state его не видит; объекты хранятся, а не `spl_object_id`, т.к. id
освобождённого объекта переиспользуется.)

Leakage-тесты (`tests/Feature/Lifecycle/`):
1. `HttpLifecycleTest`: два последовательных запроса в одном приложении с разными акторами/пространствами (actor A в space
   `default` отправляет сообщение; actor B в space `support` (фикстура space provider) читает каналы) → ответ B не содержит данных A,
   `app(ChatManager::class)` после `app()->forgetScopedInstances()` — новый инстанс, `RuntimeDefinitions` — тот же инстанс (`===`).
2. `QueueLifecycleTest` — код выше (daemon-воркер, `database`-очередь, `loadLaravelMigrations()`): два разных `ChatManager` (scoped сброшен
   `resetScope` воркера, `http-01` §3), один `RuntimeDefinitions`.
3. `QueueRestartTest`: job 1 → `artisan('queue:restart')` → `queue:work --stop-when-empty` завершается (restart-сигнал, exit 0) →
   новый `queue:work --stop-when-empty` обрабатывает job 2 с той же конфигурацией (digest одинаков) — G-02.

Кэш-комбинации — `scripts/test-consumer-install.sh`, функция `run_row` (before → after):
```bash
    export CHATOM_SMOKE_PROVIDERS="$(profile_providers "$profile")"
-   php artisan config:cache --no-interaction
-   php smoke.php
+   # uncached, then fully optimized (config/route/event/view + chatom:optimize), then cleared again
+   php smoke.php > smoke-uncached.txt
+   php artisan optimize --no-interaction
+   test -f bootstrap/cache/chatom.php || die "chatom:optimize did not run under optimize"
+   php smoke.php > smoke-optimized.txt
+   php artisan optimize:clear --no-interaction
+   test ! -f bootstrap/cache/chatom.php || die "chatom:clear did not run under optimize:clear"
+   diff smoke-uncached.txt smoke-optimized.txt || die "definitions differ with and without optimize"
```
`tests/Consumer/smoke.php` в конце печатает `chatom-definitions-digest=<app(RuntimeDefinitions::class)->digest>` и
`chatom-settings=<count(...->settings)>` (одна строка каждая) — сравнение выше доказывает идентичность поведения с кэшем и без.

Провайдеры (G-04): `tests/Arch/ProviderRegistrationTest.php` — для каждого пакетного провайдера фиксирует ожидаемые множества:
publish-теги (`ServiceProvider::publishableGroups()` после boot, фильтр `chatom*`), команды (`Artisan::all()` с префиксом `chatom:`),
config-секции (`CONFIG_SECTIONS`), optimize-команды; ожидаемое — таблица в тесте (заполняется фактическим выводом на зелёном
дереве и сверяется с правилом `chatom-<pkg>-<kind>`: core — `chatom-config`, `chatom-migrations`; companion — `chatom-<pkg>-config`,
`chatom-<pkg>-migrations`); провайдер без бизнес-логики — правило ревью (не тест).


### Уточнение P05.5 при исполнении (2026-09-29, принято владельцем)

Таблица выше и §3.6 досье расширены по фактическим singleton-цепочкам. Помимо прямых constructor capture, арх-тест обходит
объектный граф singleton и запрещает захват scoped-объектов. HTTP и daemon jobs проверяют presence через публичный `Chatom::realtime()`.
`IsolatedSpaceDatabase` сохраняет static entrypoints, но все списки ресурсов принадлежат application-owned `IsolatedSpaceResources`;
cleanup подтверждается тестом после `ChatomConfig::set()` и `forgetScopedInstances()`. Scoped tracker не подходит: reset потерял бы cleanup.

Consumer smoke должен завершаться exit 1 при Throwable и печатать success/digest/settings только после всех проверок.
Скрипт проверяет эти три строки для каждого режима до сравнения и записи receipt: одинаковые тексты исключения не доказывают parity.
Core actor-фикстура наследует consumer User и реализует Actor, поэтому штатный EloquentUserProvider её распознаёт;
config/definitions после boot не переопределяются и optimized cache действительно используется.
