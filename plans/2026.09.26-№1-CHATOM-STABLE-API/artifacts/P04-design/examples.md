# P04 — examples (готовый код, before/after, worked examples)

`D=plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P04-design`. Файлы под `$D/code/` — **готовые к копированию**
(путь внутри `code/` = путь в репозитории). Проверено при дизайне (PHP 8.3 хоста + `nikic/php-parser ^5.4`,
`phpstan/phpdoc-parser ^2.3` в scratch): гейт на фикстурах даёт ровно `$D/code/tests/Arch/fixtures/api/expected-violations.txt`
(11 строк, два прогона байт-в-байт), манифест детерминирован (sha256 двух прогонов равен), ядро DTO/исключений —
`$D/facts/kernel-worked-example.{php,out}`. Имена — после P03 (`module-map-p03.csv` + `rename-rules-p03.csv`).

## §P04.1-files — карта «файл → источник»

| Файл в репозитории | Источник |
|:--|:--|
| `packages/core/src/Attributes/{Api,Spi}.php` | `$D/code/packages/core/src/Attributes/*` дословно |
| `tests/Arch/Support/ApiSurface.php` | `$D/code/tests/Arch/Support/ApiSurface.php` дословно |
| `tests/Arch/Support/ApiManifest.php` | `$D/code/tests/Arch/Support/ApiManifest.php` дословно |
| `tests/Arch/Support/ApiManifestPlatform.php` | §P04.1-platform |
| `tests/Arch/ApiClassificationTest.php` | §P04.1-gate-test |
| `tests/Arch/ApiManifestTest.php` | §P04.1-manifest-test |
| `tests/Arch/api-classification-baseline.json` | генерируется (§P04.1-baseline) |
| `tests/Arch/fixtures/api/**` (+ `expected-violations.txt`) | `$D/code/tests/Arch/fixtures/api/**` дословно |
| `scripts/generate-api-manifest.php` | §P04.1-generator |
| `packages/<pkg>/resources/contracts/php-api.json` ×9 | генерируется |
| удаляются: `tests/Arch/PublicApiSnapshotTest.php`, `tests/Arch/Support/PublicApiSnapshot.php`, `tests/Arch/__snapshots__/api-surface.snapshot.php`, `scripts/update-api-snapshot.sh` | §P04.1-retire |

## §P04.1-rules — правила гейта (нормативно; реализованы в `ApiSurface`)

| Правило | Нарушение | Строка |
|:--|:--|:--|
| R1 | тип с сегментом `\Internal\` несёт `#[Api]`/`#[Spi]` | `R1 <fqcn> internal type carries #[Api]` |
| R2 | тип вне `\Internal\` без маркера | `R2 <fqcn> unclassified` |
| R3 | оба маркера / маркер с недопустимыми аргументами (исключение конструктора атрибута) | `R3 <fqcn> double-marked` · `R3 <fqcn> invalid-marker: …` |
| R4 | форма: `#[Api]`-трейт; `#[Api]`-класс не `final` и не `Throwable`; `#[Spi(IMPLEMENT)]` на `final`-классе/enum; `#[Spi(CALL)]`-трейт | `R4 <fqcn> …` |
| R5 | сигнатурная утечка: родитель, интерфейсы, public (+protected у не-final) методы/свойства, phpdoc `@param/@return/@throws/@var/@extends/@implements/@method/@property`, generics, `@template`-имена исключены. `Api` → только `Api`, built-in PHP, `Psr\`, `Carbon\CarbonInterface`, `Carbon\CarbonImmutable`, `Illuminate\Contracts\`; `Spi` → то же + `Spi` + `Illuminate\`, `Symfony\Component\HttpFoundation\`. Ссылка на `\Internal\` — всегда утечка; на неклассифицированный тип — не R5 (его ловит R2) | `R5 <fqcn> <member>() -> <type> (<internal|spi in api signature|external type not allowed for #[Api]|unknown type>)` |
| R6 | файл пакета B ссылается (любой `Name`-узел + phpdoc) на тип пакета A≠B, который `\Internal\` или не классифицирован | `R6 <path> <B> -> <A>:<fqcn> (<internal|unclassified>)` |

Методы/свойства из трейтов и родителей **вне** `packages/` не проверяются (это API фреймворка). Сортировка строк — `sort()` (байтовая).

## §P04.1-attributes — Api/Spi

`$D/code/packages/core/src/Attributes/Api.php`, `Spi.php`. `Spi::IMPLEMENT = 'implement'`, `Spi::CALL = 'call'`; `since` — `MAJOR.MINOR`
(в P04 везде `'1.0'`). Оба атрибута сами помечены (`#[Api]` и `#[Spi(kind: Spi::CALL, …)]` — атрибут `Spi` вызывает автор плагина).
`ArchitectureGateScanner::CORE_MODULES` += `'Attributes'` (32 модуля, D-P04-03), генератор карты модулей P03 не перезапускается.

## §P04.1-gate-test — `tests/Arch/ApiClassificationTest.php`

```php
<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\ApiSurface;

const API_BASELINE = __DIR__.'/api-classification-baseline.json';

/** @return list<string> */
function apiBaseline(): array
{
    if (! is_file(API_BASELINE)) {
        return [];
    }
    $json = json_decode((string) file_get_contents(API_BASELINE), true, flags: JSON_THROW_ON_ERROR);

    return $json['violations'];
}

it('classifies every public type and leaks nothing across layers or packages', function (): void {
    $current = ApiSurface::fromRoot(dirname(__DIR__, 2))->violations();

    if (getenv('CHATOM_UPDATE_API_BASELINE') === '1') {
        $grown = array_values(array_diff($current, apiBaseline()));
        // Shrink-only: the first write creates the file; afterwards a new violation is fixed, never baselined.
        expect(is_file(API_BASELINE) ? $grown : [])->toBe([]);
        file_put_contents(API_BASELINE, json_encode(
            ['schema' => 'chatom.api-baseline/1', 'violations' => $current],
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        )."\n");

        return;
    }

    $baseline = apiBaseline();
    expect(array_values(array_diff($current, $baseline)))->toBe([])      // new violations
        ->and(array_values(array_diff($baseline, $current)))->toBe([]); // stale baseline lines
});

it('reports every rule on the negative fixtures', function (): void {
    $root = __DIR__.'/fixtures/api';
    $prefix = 'Chatom\\Tests\\Fixtures\\Api\\';
    spl_autoload_register(static function (string $class) use ($root, $prefix): void {
        foreach ([$prefix.'Forum\\' => $root.'/packages/forum/src/', $prefix => $root.'/packages/core/src/'] as $ns => $dir) {
            if (str_starts_with($class, $ns)) {
                $file = $dir.str_replace('\\', '/', substr($class, strlen($ns))).'.php';
                if (is_file($file)) {
                    require_once $file;
                }

                return;
            }
        }
    });
    $surface = new ApiSurface($root, ['core' => $root.'/packages/core/src', 'forum' => $root.'/packages/forum/src'], $prefix);

    expect($surface->violations())->toBe(file($root.'/expected-violations.txt', FILE_IGNORE_NEW_LINES));
});
```
Фикстуры не должны попадать в автозагрузку/анализ продукта: `phpstan.neon` `excludePaths` += `tests/Arch/fixtures/api`;
`pint.json` `exclude` += `tests/Arch/fixtures/api`; `rector.php` `->withSkip([__DIR__.'/tests/Arch/fixtures/api'])` (если skip-список есть — дописать).

## §P04.1-baseline — формат и эталон

```json
{
    "schema": "chatom.api-baseline/1",
    "violations": [
        "R2 Chatom\\Actors\\Contracts\\Actor unclassified",
        "R6 packages/forum/src/Topics/Internal/Actions/CreateTopicAction.php forum -> core:Chatom\\Spaces\\SpaceTransaction (unclassified)"
    ]
}
```
Эталон P04.1 (VERIFY-AT-EXEC): R2 = число строк `$D/classification-p04.tsv` (276 ± типы, добавленные/удалённые отклонениями P02/P03; `Attributes\*`
классифицированы и в baseline не попадают); R1/R3/R4 = 0; R5 = 0 (классифицированы только атрибуты); R6 ≈ число пар (файл, тип) из
`$D/facts/xpkg-final.tsv` без строк `importer=core` (≈ 400; P02.3/P02.4 уже убрали core→companion).
Кто вычёркивает строки: P04.3 — исключения/коды; P04.2 — Application API; P04.6 — события; P04.4 — всё остальное; P04.5 — удаляет файл (strict).

## §P04.1-manifest-test — `tests/Arch/ApiManifestTest.php`

```php
<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\ApiManifest;
use Chatom\Tests\Arch\Support\ApiManifestPlatform;
use Chatom\Tests\Arch\Support\ApiSurface;
use Chatom\Tests\TestCase;

uses(TestCase::class);

it('keeps every php-api.json manifest in sync with the code', function (): void {
    $root = dirname(__DIR__, 2);
    $surface = ApiSurface::fromRoot($root);
    $manifests = (new ApiManifest($surface))->build(ApiManifestPlatform::collect($this->app, $root));

    foreach ($manifests as $package => $manifest) {
        $path = ApiManifest::path($root, $package);
        $encoded = ApiManifest::encode($manifest);
        if (getenv('CHATOM_UPDATE_API_MANIFEST') === '1') {
            @mkdir(dirname($path), 0755, true);
            file_put_contents($path, $encoded);

            continue;
        }
        expect(is_file($path))->toBeTrue("Missing {$path}: run php scripts/generate-api-manifest.php")
            ->and((string) file_get_contents($path))->toBe($encoded);
    }
    // No orphan manifest for a package that no longer has a surface.
    $expected = array_map(static fn (string $p): string => ApiManifest::path($root, $p), array_keys($manifests));
    expect(array_values(array_diff(glob($root.'/packages/*/resources/contracts/php-api.json') ?: [], $expected)))->toBe([]);
});
```

## §P04.1-platform — `tests/Arch/Support/ApiManifestPlatform.php`

Переносит коллекторы `PublicApiSnapshot::{configKeys,routes,commands,publishTags,middlewareAliases,packages}` (их тела — база) с
разбиением по пакету. Пакет объекта = пакет файла класса, который его объявляет (`ApiManifestPlatform::packageOfFile()`:
`packages/<p>/…` → `<p>`).

```php
final class ApiManifestPlatform
{
    /** @return array<string, array<string, mixed>> package => platform */
    public static function collect(Application $app, string $root): array
    {
        $app->make(Kernel::class)->bootstrap();
        $out = [];
        foreach (glob($root.'/packages/*/composer.json') ?: [] as $manifest) {
            $package = basename(dirname($manifest));
            $json = json_decode((string) file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
            $out[$package]['composer'] = $json['name'];
            $out[$package]['providers'] = $json['extra']['laravel']['providers'] ?? [];
            foreach (glob(dirname($manifest).'/config/*.php') ?: [] as $file) {
                $key = basename($file, '.php');                  // chatom, chatom-webhooks, …
                $flat = [];
                self::flatten($key, (array) $app['config']->get($key, []), $flat);   // body of PublicApiSnapshot::flattenConfig
                ksort($flat);
                $out[$package]['config'] = [...($out[$package]['config'] ?? []), ...$flat];
            }
        }
        foreach (self::routes() as $row) {          // PublicApiSnapshot::routes() rows + 'controller' FQCN
            $out[self::packageOfClass($row['controller'])]['routes'][] = ['name' => $row['name'], 'method' => $row['method'], 'uri' => $row['uri']];
        }
        foreach (self::commands($app) as $row) {    // PublicApiSnapshot::commands() rows + command class
            $out[self::packageOfClass($row['class'])]['commands'][] = ['name' => $row['name'], 'signature' => $row['signature']];
        }
        foreach (ServiceProvider::publishableGroups() as $tag) {
            if (! str_starts_with($tag, 'chatom')) {
                continue;
            }
            foreach (ServiceProvider::publishableProviders() as $provider) {
                if (ServiceProvider::pathsToPublish($provider, $tag) !== [] && str_starts_with($provider, 'Chatom\\')) {
                    $out[self::packageOfClass($provider)]['publishTags'][] = $tag;
                }
            }
        }
        foreach ($app->make('router')->getMiddleware() as $alias => $class) {
            if (str_starts_with($alias, 'chatom.')) {
                $out[self::packageOfClass($class)]['middleware'][] = $alias.' => '.$class;
            }
        }
        // sort every list (routes by name,method,uri; commands by name; tags/middleware by value), ksort packages
        return self::sorted($out);
    }
}
```
`routes()` берёт `$route->getControllerClass()` (Laravel ≥ 11), маршруты без контроллера (closure) → пакет `core` только если имя
`chatom.*` и файл маршрутов core (иначе — стоп: закрытых маршрутов в пакетах нет, `RAG:—` `git grep "Route::.*function"` пуст).

## §P04.1-generator — `scripts/generate-api-manifest.php`

```php
#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Regenerates packages/*/resources/contracts/php-api.json (the SemVer snapshot) twice and requires byte-identical
 * output. Usage: php scripts/generate-api-manifest.php [--check]  (--check: no write, exit 1 when stale)
 */
$root = dirname(__DIR__);
$check = in_array('--check', $argv, true);
$run = static function (bool $write) use ($root): int {
    $env = $write ? 'CHATOM_UPDATE_API_MANIFEST=1 ' : '';
    passthru('cd '.escapeshellarg($root).' && '.$env.'vendor/bin/pest tests/Arch/ApiManifestTest.php --colors=never', $code);

    return $code;
};
$hash = static fn (): string => hash('sha256', implode('', array_map(
    static fn (string $f): string => $f.hash_file('sha256', $f), glob($root.'/packages/*/resources/contracts/php-api.json') ?: [],
)));
if ($check) {
    exit($run(false));
}
$run(true);
$first = $hash();
$run(true);
if ($first !== $hash()) {
    fwrite(STDERR, "php-api manifests are non-deterministic\n");
    exit(1);
}
exit($run(false));
```
`composer.json` scripts: `"test:api-manifest": "vendor/bin/pest tests/Arch/ApiManifestTest.php"`, `"generate:api-manifest": "php scripts/generate-api-manifest.php"`,
`"test:api-classification": "vendor/bin/pest tests/Arch/ApiClassificationTest.php"`; удалить `test:api-snapshot`, `test:api-snapshot:update`
(+ их `scripts-descriptions`). `.github/workflows/ci.yml:55` `run: composer test:api-snapshot` → `run: composer test:api-manifest && composer test:api-classification`.
`require-dev` += `"nikic/php-parser": "^5.4"`, `"phpstan/phpdoc-parser": "^2.3"` (прямые зависимости гейта; composer-dependency-analyser P01.2 иначе
пометит shadow dependency).

## §P04.1-retire — замена старого snapshot

- `git rm tests/Arch/PublicApiSnapshotTest.php tests/Arch/Support/PublicApiSnapshot.php tests/Arch/__snapshots__/api-surface.snapshot.php scripts/update-api-snapshot.sh`.
- `pint.json` exclude `tests/Arch/__snapshots__` оставить (там `client-surface.snapshot.txt`).
- `scripts/test-quality-sensitivity.sh` секция `GATE-SNAPSHOT` → заменить секцией `GATE-API` (§P04.1-sensitivity).
- Docs claim gate: §P04.1-claim-gate. `docs/reference/api-snapshot.md` — переписывает P04.5; в P04.1 заменить в нём имена команд
  (`composer test:api-snapshot:update` → `php scripts/generate-api-manifest.php`, путь golden → `packages/<pkg>/resources/contracts/php-api.json`).

## §P04.1-claim-gate — `scripts/docs-claim-gate.php` и `DocsClaimGateTest`

Before: `$snapshot = require $root.'/tests/Arch/__snapshots__/api-surface.snapshot.php';` (`scripts/docs-claim-gate.php:166`,
`tests/Consumers/Docs/DocsClaimGateTest.php:27`). After — совместимый вид из манифестов (утверждения `provider-discovered`,
`snapshot-contract-methods`, `snapshot-facade-methods`, `snapshot-command` сохраняют имена и логику):

```php
/** Snapshot-shaped view of the php-api manifests for the claim assertions. */
function chatomDocsSurface(string $root): array
{
    $view = ['contracts' => [], 'facade' => [], 'commands' => [], 'packages' => []];
    foreach (glob($root.'/packages/*/resources/contracts/php-api.json') ?: [] as $file) {
        $m = chatomDocsLoadJson($file);
        foreach ($m['types'] as $fqcn => $t) {
            if ($t['kind'] === 'interface') {
                $view['contracts'][$fqcn] = array_values($t['methods'] ?? []);
            }
        }
        foreach ($m['platform']['commands'] ?? [] as $c) {
            $view['commands'][] = $c;
        }
        foreach ($m['platform']['providers'] ?? [] as $p) {
            $view['packages'][] = ['name' => $m['platform']['composer'], 'provider' => $p];
        }
    }
    $core = chatomDocsLoadJson($root.'/packages/core/resources/contracts/php-api.json');
    $view['facade'] = array_keys($core['types']['Chatom\\Chatom']['methods'] ?? []);   // accessor names

    return $view;
}
```
`claim-manifest.json`: у 4 claims `fixture` → `packages/core/resources/contracts/php-api.json`; `snapshot-contract-methods` сравнивает
строки сигнатур манифеста (формат `ApiManifest::signature`, ведущий `\` у классов). `EXT-CHATABLE` (после P03 — `Chatom\Actors\Contracts\Actor`)
и `API-FACADE-CORE` меняют `methods` в P04.2 (новые accessors), не в P04.1.

## §P04.1-sensitivity — секция `GATE-API` (`scripts/test-quality-sensitivity.sh`)

```bash
# GATE-API — an unmarked public type must turn the classification gate red
copy="$TMP/api-gate"
mkdir -p "$copy"
target="$ROOT/packages/core/src/Support/Data/SensitivityProbe.php"
cat > "$target" <<'PHP'
<?php

declare(strict_types=1);

namespace Chatom\Support\Data;

final class SensitivityProbe {}
PHP
if (cd "$ROOT" && vendor/bin/pest tests/Arch/ApiClassificationTest.php --filter='classifies every public type' >"$copy/out.txt" 2>&1); then
  rm -f "$target"
  fail "GATE-API stayed green on an unclassified public type"
fi
rm -f "$target"
grep -q 'R2 Chatom\\\\Support\\\\Data\\\\SensitivityProbe unclassified' "$copy/out.txt" || fail "GATE-API red for the wrong reason"
log "GATE-API red on unclassified probe"
```
(Каталог `Support/Data` существует с P04.2 (`Page`); в P04.1 — `packages/core/src/Support/SensitivityProbe.php`, namespace `Chatom\Support`,
строка ожидания — `R2 Chatom\\\\Support\\\\SensitivityProbe unclassified`; P04.2 правит путь секции.)

## §P04.1-examples — `tests/Consumers/Laravel/ExampleSurfaceTest.php`

After P03 тест запрещает `\Internal\`. P04.1: для каждого `use Chatom\…` в `examples/**/*.php` — тип классифицирован `Api` или `Spi`
(`ApiSurface::fromRoot($root)->classify($fqcn)['layer'] !== 'none'`) **или** числится в baseline строкой `R2 <fqcn> unclassified`
(до P04.5). Ожидаемое сообщение нарушения: `"<file> imports unclassified/internal <fqcn>"`.

## §P04.3-errors — исключения и коды

Готовый код: `$D/code/packages/core/src/Errors/{Enums/ErrorCategory.php,Enums/ErrorCode.php (выдержка),Exceptions/ChatomException.php,Exceptions/InvalidCommandException.php}`.
Worked example (`$D/facts/kernel-worked-example.out`): `ActorRef::of('User', 1)` → `invalid_command invalid true {"command":…,"field":"type"}`;
контекст `api_key` → `InvalidArgumentException`; код `Bad-Code` → `InvalidArgumentException`; `attachments.too_large` принят.

Подкласс (before → after), `Chatom\Channels\Exceptions\ChannelNotFoundException`:
```php
// before (P03 names): final class ChannelNotFoundException extends ChatomException { public static function forId(string $id): self { return new self("Channel [{$id}] not found."); } }
#[Api(since: '1.0')]
final class ChannelNotFoundException extends ChatomException
{
    public static function forId(string $id): self
    {
        return new self(ErrorCode::ChannelNotFound->value, ErrorCode::ChannelNotFound->category(), "Channel [{$id}] not found.", ['channel' => $id]);
    }
}
```
Transition-исключения (`Channel|Membership|Message|Pin|Reaction`TransitionException): свойство `outcome` (`*TransitionCode`) удаляется из API;
фабрика `fromOutcome(<Internal>\…TransitionCode $outcome, string $message)` → `new self(ErrorCode::from($outcome->value)->value, …)`
(значения кодов исходов уже равны `ErrorCode` — так работал `ErrorRegistry::fromOutcome`; исход без кода → `LogicException` в фабрике).
`ReceiptConflictException`: `receiptCode` → код `fingerprint_mismatch|fingerprint_version` при конструировании (логика `ErrorRegistry` стр. 67–73).

Companion-коды — собственный enum пакета, значения `<slug>.<code>` (`slug` = имя каталога пакета, `-` → `_`):
```php
namespace Chatom\Attachments\Enums;

#[Api(since: '1.0')]
enum AttachmentsErrorCode: string
{
    case TooLarge = 'attachments.too_large';
    case Disabled = 'attachments.disabled';

    public function category(): ErrorCategory
    {
        return match ($this) {
            self::TooLarge => ErrorCategory::TooLarge,
            self::Disabled => ErrorCategory::Invalid,
        };
    }
}
```
Таблица кодов companions (нормативно): attachments `TooLarge`/`Disabled` (выше); voice-message `Chatom\VoiceMessage\Enums\VoiceMessageErrorCode::ProbeUnavailable = 'voice_message.probe_unavailable'` (Unavailable;
`MediaProbeUnavailableException` → extends `ChatomException`); forum `Chatom\Forum\Enums\ForumErrorCode::SpaceMisconfigured = 'forum.space_misconfigured'` (Internal).
Ядро: `ErrorCode::AttachmentTooLarge|AttachmentsDisabled` удаляются; добавляются `InvalidCommand` (Invalid), `UnknownActorType` (Invalid), `ActorNotFound` (NotFound),
`UnknownEvent` (Invalid; `UnknownEventException` → extends `ChatomException`). `MessageRejectedException(reason: 'attachments_disabled')` в
`ValidateAttachments` (attachments) → `throw AttachmentsDisabledException::forSpace($space)`.

HTTP (одна карта, `Chatom\Http\Internal\Contract\ErrorStatus`):
```php
public static function http(ErrorCategory $category): int
{
    return match ($category) {
        ErrorCategory::NotFound => 404, ErrorCategory::Forbidden => 403, ErrorCategory::Unauthenticated => 401,
        ErrorCategory::PreconditionFailed => 412, ErrorCategory::Conflict => 409, ErrorCategory::RateLimited => 429,
        ErrorCategory::TooLarge => 413, ErrorCategory::Unavailable => 503, ErrorCategory::NotImplemented => 501,
        ErrorCategory::Internal => 500, ErrorCategory::Invalid => 422,
    };
}
```
`renderChatomException`: `'error' => $exception->errorCode()`, status `ErrorStatus::http($exception->category())`. `HttpError::abort(ErrorCode $c, …)` →
status из `$c->category()`. `ErrorRegistry` удаляется; `Plugins\Legacy\ProvidesErrorCode` удаляется (исключение само несёт код).
Категории ядра = прежние статусы `ErrorStatus` (§3.6 досье) → HTTP-статусы и golden не меняются, кроме двух кодов attachments (`error` меняет строку).

Тест уникальности (`tests/Arch/ErrorCodesTest.php`):
```php
it('keeps error codes unique and owned by their package', function (): void {
    $surface = ApiSurface::fromRoot(dirname(__DIR__, 2));
    $seen = [];
    foreach ($surface->types() as $fqcn => $owner) {
        if (! enum_exists($fqcn) || ! str_ends_with($fqcn, 'ErrorCode')) {
            continue;
        }
        $slug = str_replace('-', '_', $owner['package']);
        foreach ($fqcn::cases() as $case) {
            $pattern = $owner['package'] === 'core' ? '/^[a-z][a-z0-9_]*$/' : '/^'.preg_quote($slug, '/').'\.[a-z][a-z0-9_]*$/';
            expect($case->value)->toMatch($pattern)->and($seen)->not->toHaveKey($case->value)
                ->and($case->category())->toBeInstanceOf(ErrorCategory::class);
            $seen[$case->value] = $fqcn;
        }
    }
    expect(count($seen))->toBeGreaterThan(40);
});
```
TS (`packages/core/js/src/types.ts`, union `ChatomErrorCode`): убрать `"attachment_too_large"`, `"attachments_disabled"`; добавить
`| \`${string}.${string}\`` перед `(string & {})` (плагинные коды). Docs: `docs/reference/rest-wire.md` таблица кодов, `docs/reference/rest-api.md:703–705`,
`docs/features/attachments-and-search.md:80,208,210` — новые строки кодов.

## §P04.2-api — Application API (нормативная таблица)

Все DTO — `final readonly class`, `#[Api(since: '1.0')]`, в `Chatom\<Module>\Data\`; интерфейсы — `Chatom\<Module>\Contracts\<Module>`;
реализации — `final readonly class Chatom\<Module>\Internal\Services\<Module>Api` (делегируют существующим сервисам, мапят модели во views
через `Chatom\<Module>\Internal\Views\<Entity>ViewMapper`). `?SpaceId $space = null` → default space. Ошибки — только `ChatomException`-подклассы.

| Интерфейс | Метод | Вход (поля) | Выход | Делегирует (после P03) |
|:--|:--|:--|:--|:--|
| `Spaces` | `find` | `FindSpace{space: SpaceId}` | `SpaceView` | `SpaceDefinitions`/`SpaceRegistry::get` |
| | `default` | — (`DefaultSpace{}` не нужен: метод без аргумента, D-P04-09) | `SpaceView` | `SpaceRegistry::default` |
| | `all` | — | `list<SpaceView>` | `SpaceRegistry::all` |
| `Channels` | `create` | `CreateChannel{space?, type: string, createdBy: ActorRef, name?, title?, members: list<ActorRef>=[], settings=[], extraData=[]}` | `ChannelView` | `ChannelService::create` |
| | `openDirect` | `OpenDirectChannel{space?, first: ActorRef, second: ActorRef}` | `ChannelView` | `ChannelService::direct` |
| | `find` | `FindChannel{channel: ChannelId, space?}` | `ChannelView` | `ChannelService::find` (null → `ChannelNotFoundException`) |
| | `query` | `QueryChannels{viewer: ActorRef, space?, type?, includeArchived=false, cursor?, limit?}` | `Page<ChannelView>` | `ChannelService::query` |
| | `update` | `UpdateChannel{channel, space?, actor: ActorRef, expectedRevision: int, name?, title?, settings?, extraData?}` (null = не менять) | `ChannelView` | `ChannelService::update` |
| | `archive` / `unarchive` | `ArchiveChannel` / `UnarchiveChannel{channel, space?, actor, expectedRevision}` | `ChannelView` | `archive`/`unarchive` |
| | `delete` | `DeleteChannel{channel, space?, actor, expectedRevision}` | `void` | `delete` |
| `Members` | `add` | `AddMember{channel, space?, member: ActorRef, role: MemberRole=Member, actor: ?ActorRef}` | `MemberView` | `ChannelService::addMember` |
| | `remove` | `RemoveMember{channel, space?, member, actor?}` | `void` | `removeMember` |
| | `changeRole` | `ChangeMemberRole{channel, space?, member, role, expectedRevision: ?int, actor?}` | `MemberView` | `updateRole` |
| | `mute` / `unmute` | `MuteMember{channel, space?, member, until: ?DateTimeImmutable, actor?}` / `UnmuteMember{channel, space?, member, actor?}` | `MemberView` | `mute`/`unmute` |
| `Messages` | `send` | `SendMessage` (код — `$D/code/…/Messages/Data/SendMessage.php`) | `SendMessageResult{message: MessageView, receipt: ReceiptCode}` | `MessageService::send` |
| | `edit` | `EditMessage{message: MessageId, space?, actor, content: MessageDocument, expectedRevision: ?int, extraData: ?array}` | `MessageView` | `edit` |
| | `delete` | `DeleteMessage{message, space?, actor, scope: DeleteScope, expectedRevision: int}` | `void` | `delete` |
| | `find` | `FindMessage{message, space?}` | `MessageView` | `MessageRepository::find` (null → `MessageNotFoundException`) |
| | `history` | `MessageHistory{channel, space?, cursor?, limit?}` | `Page<MessageView>` | `history` |
| `Reactions` | `add` / `remove` | `AddReaction` / `RemoveReaction{message, space?, actor, emoji: string}` | `void` | `ReactionService::add/remove` |
| | `summary` | `ReactionSummary{message, space?, viewer: ?ActorRef}` | `list<ReactionView>` | `summary` |
| `Pins` | `pin` | `PinMessage{message, space?, actor}` | `PinView` | `PinService::pin` |
| | `unpin` | `UnpinMessage{message, space?, actor}` | `void` | `unpin` |
| | `list` | `ListPins{channel, space?, cursor?, limit?}` | `Page<PinView>` | `pinsFor` |
| `Mentions` | `list` | `ListMentions{actor, space?, cursor?, limit?}` | `Page<MentionView>` | `MentionService::forActor` |
| `ReadState` | `markRead` | `MarkRead{channel, space?, reader: ActorRef, upTo: ?MessageId}` | `void` | `ReadReceiptService::markRead` |
| | `unreadCount` | `UnreadCount{channel, space?, actor}` | `int` | `unreadCount` |
| | `totalUnread` | `TotalUnread{actor, space?}` | `int` | `totalUnread` |
| | `readBy` | `ReadBy{message, space?}` | `list<ActorRef>` | `readBy` |
| `Documents` | `act` | `ActOnNode{message, space?, instanceId: string, actionId: string, value: mixed, actor, idempotencyKey: ?string}` | `NodeActionResult{instanceId, version: int, data: array<string,mixed>, viewerState: ?array<string,mixed>, receipt: ReceiptCode}` | `ExtensionActionService::act` (ключи массива → поля; расхождение ключей — стоп) |
| `Realtime` | `startTyping` / `stopTyping` | `StartTyping` / `StopTyping{channel, space?, actor}` | `void` | `TypingService::start/stop` |
| | `typing` | `TypingIn{channel, space?}` | `list<ActorRef>` | `typingIn` |
| | `heartbeat` / `markOffline` | `Heartbeat` / `MarkOffline{actor}` | `void` | `PresenceService` |
| | `isOnline` / `lastSeen` | `PresenceOf{actor}` | `bool` / `?DateTimeImmutable` | `isOnline`/`lastSeen` |
| | `online` | `OnlineIn{channel, space?}` | `list<ActorRef>` | `onlineInChannel` |

Views (поля = ключи HTTP Resource в camelCase, §3.5 досье; типы: id → `*Id`, актор → `ActorRef`, время → `DateTimeImmutable`):
`SpaceView{id: SpaceId, features: list<string>, channelTypes: list<string>}`;
`ChannelView{id, space: SpaceId, type, name?, title?, frozen: bool, revision: int, memberCount: int, settings: array, extraData: array, lastMessageAt?, archivedAt?, lockedAt?, createdAt, updatedAt}`;
`MessageView{id: MessageId, channel: ChannelId, sender: ActorRef, type: MessageType, status: MessageStatus, content: MessageDocument, body: string, silent: bool, replyTo: ?MessageId, parent: ?MessageId, replyCount: int, reactions: list<ReactionView>, clientMessageId?, position: int, revision: int, extraData: array, nodes: list<ResolvedExtension>, contributions: array<string,mixed>, extra: array<string,mixed>, editedAt?, createdAt, updatedAt}`
(`viewer_state` — только HTTP/wire; `attachments` → `contributions['attachments']`);
`MemberView{channel, actor: ActorRef, role: MemberRole, unreadCount: int, notifications: string, joinedAt, leftAt?, mutedUntil?, lastReadAt?, lastReadMessage: ?MessageId}`;
`PinView{channel, message: MessageId, pinnedBy: ActorRef, pinnedAt}`; `MentionView{message, channel, mentioned: ActorRef, createdAt}`;
`ReactionView{emoji: string, count: int, reactedByViewer: bool}`.

Фасад/корень (`Chatom\Chatom`, `final readonly`, `#[Api]`): `spaces(): Spaces, channels(): Channels, members(): Members, messages(): Messages,
reactions(): Reactions, pins(): Pins, mentions(): Mentions, readState(): ReadState, documents(): Documents, realtime(): Realtime`.
`Chatom\Facades\Chatom` — `@method static` ровно эти 10 строк. Удаляются `readReceipts()`, `typing()`, `presence()`, `space()`, `spaces()`
(старый registry-accessor), `registerSpace()` (регистрация space — SPI P04.4).

Адаптер (эталон паттерна):
```php
#[\Override] public function send(SendMessage $command): SendMessageResult
{
    $space = $this->spaces->resolve($command->space);               // SpaceId|null -> Space (UnknownSpaceException)
    $sender = $this->actors->resolve($command->sender);              // ActorRef -> Actor (ActorNotFoundException / UnknownActorTypeException)
    $result = $this->messages->sendWithReceipt(new SendMessageData(  // internal DTO (renamed Internal\Data\SendMessageInput)
        channelId: $command->channel->value, sender: $sender, body: $command->content->plainText(), content: $command->content,
        type: $command->type, space: $space->getId(), replyToId: $command->replyTo?->value, parentId: $command->parent?->value,
        contributions: $command->contributions, extraData: $command->extraData, clientMessageId: $command->clientMessageId, silent: $command->silent,
    ));

    return new SendMessageResult(message: $this->views->message($result->message, $space), receipt: $result->code);
}
```
`SendMessageData`/`EditMessageData`/`CreateChannelData`/`QueryChannelsData` не удаляются физически, а переезжают в `…\Internal\Data\` под именами
`SendMessageInput`, `EditMessageInput`, `CreateChannelInput`, `QueryChannelsInput` (вход внутренних сервисов/HTTP-контроллеров до P06).

Акторы: `Chatom\Actors\Contracts\ActorProvider` (`$D/code/…/Actors/Contracts/ActorProvider.php`), `Chatom\Actors\Contracts\ActorDirectory`
(`#[Spi(kind: Spi::CALL)]`: `resolve(ActorRef): Actor`, `resolveMany(list<ActorRef>): array<string, Actor>` (ключ `(string) $ref`), `refOf(Actor): ActorRef`,
`kindOf(ActorRef): ActorKind`, `authenticate(Request): ?ActorRef`), реализация `Chatom\Actors\Internal\Services\ActorRegistry` (провайдеры из
`chatom.actors.providers` — список FQCN; дубль `type()` или неизвестный тип → `InvalidConfigurationException` при boot).
Дефолт: `Chatom\Actors\Internal\Providers\EloquentUserProvider` (`type() = 'user'`, `kind() = Human`, модель — `chatom.actors.user_model`,
по умолчанию значение прежнего `chatom.user_model`; `fromRequest` = прежний `ActorProvider::resolveFromRequest` дефолтной реализации).
До P07.3 (нет колонок `*_type`): views строят `ActorRef` из `*_id` + тип провайдера, чей `recognizes()` принимает загруженную модель,
а для незагруженной — `chatom.actors.default_type` (`'user'`); это единственное место чтения (`ActorRefs::fromStoredId()`), P07.3 его удаляет.

## §P04.6-events — события на views

Before (`Chatom\Messages\Events\MessageSent`): `__construct(public Message $message, public SendMessageData $data)`.
After:
```php
#[Api(since: '1.0')]
final readonly class MessageSent implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public SpaceId $space, public MessageView $message, public ?string $clientMessageId = null) {}
}
```
Таблица полей — досье §4 P04.6. Потребители: broadcasting `BroadcastDomainEvents` (payload из view через `Chatom\Events\EventEnvelope::wrap`
с теми же ключами wire — golden REST/events не меняется), forum listeners `MarkTopicNeedsRerank`, `ProjectSearchDocument`, модель/репозиторий поиска
(берут `MessageView::$id->value`, `$channel->value`, `$body`, `$content`).

## §P04.4-spi — эскизы SPI-замен (варианты — досье §5)

```php
#[Spi(kind: Spi::CALL, since: '1.0')]
interface Authorizer
{
    public function memberOf(ChannelId $channel, ActorRef $actor, ?SpaceId $space = null): ?MemberView;
    public function can(ActorRef $actor, ChannelAction $action, ChannelId $channel, ?SpaceId $space = null): bool;
    /** @throws ActionNotAllowedException */
    public function authorize(ActorRef $actor, ChannelAction $action, ChannelId $channel, ?SpaceId $space = null): void;
}

#[Spi(kind: Spi::CALL, since: '1.0')]
interface SpaceTransactions
{
    /** @template R @param Closure(): R $work @return R */
    public function run(SpaceId $space, Closure $work): mixed;
    public function afterCommit(SpaceId $space, Closure $callback): void;
    public function connection(SpaceId $space): ConnectionInterface;
    public function schema(SpaceId $space): \Illuminate\Database\Schema\Builder;
}

#[Spi(kind: Spi::CALL, since: '1.0')]
interface SpaceDefinitions
{
    public function get(SpaceId $space): Space;
    public function has(SpaceId $space): bool;
    /** @return list<Space> */
    public function all(): array;
    public function default(): Space;
}

#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
interface AgentHandler          // PLAN2.D31 stub; registry/trigger/queue — PLAN3.P08.9
{
    public function key(): string;
    public function handle(AgentTrigger $trigger, AgentReply $reply): void;   // AgentTrigger{space, channel, message: MessageView, agent: ActorRef}; AgentReply = Spi CALL (send/edit via Messages)
}
#[Spi(kind: Spi::IMPLEMENT, since: '1.0')]
interface TriggerPolicy { public function shouldTrigger(AgentTrigger $trigger): bool; }
```
Модели (D24), вариант A (рекомендован): `abstract class Message extends Model` `#[Spi(IMPLEMENT)]` + `final class DefaultMessage extends Message`
(`…\Internal\Models\`), `chatom.models.message` по умолчанию `DefaultMessage::class`; companions получают класс через `Space::model('message')`,
не `Message::query()`. Контракт колонок — `@property`-docblock базовой модели (генерируется в manifest как `doc`-ссылки).

## §P04.5-docs — генерация и политика

`scripts/generate-api-reference.php` += `--php-api`: читает все `php-api.json` и пишет `docs/reference/public-api.md` (детерминированно):

```markdown
---
title: PHP public API
description: Generated from packages/*/resources/contracts/php-api.json — do not edit.
---
# PHP public API

## axiomasoft/chatom — Application API
### `Chatom\Messages\Contracts\Messages` <Badge text="since 1.0" />
interface
- `send(\Chatom\Messages\Data\SendMessage $command): \Chatom\Messages\Data\SendMessageResult`
…
## axiomasoft/chatom — Extension SPI (implement)
…
## axiomasoft/chatom — Extension SPI (call)
…
```
Порядок: пакеты по имени Composer; внутри — слой (Api, Spi implement, Spi call), затем FQCN; `--check` падает на дрейфе.
`docs/reference/semver-policy.md` — таблица слоёв (досье §4 P04.5), `api-snapshot.md` → про манифест, `php-exports.md`/`public-surface.md` —
ссылки на `public-api.md` вместо ручных списков.


## DA-01: два строго типизированных порта

Нормативные SPI declarations: `artifacts/P04-design/code/packages/core/src/Spaces/Contracts/{SpaceTransactions,SpaceDefinitions}.php`.
Публичный `afterCommit(SpaceId, Closure)` сохраняет space semantics; внутренний
`OperationTransactions::afterCommitOnConnection(string, Closure)` принимает уже разрешённый connection name.
ConnectionSpaceTransactions::afterCommit делегирует после `SpaceDefinitions::get($space)->connectionName()`;
OperationRunner вызывает afterCommitOnConnection. Все companions/outbox callers остаются на публичном afterCommit.
FakeDb worked example согласован, но acceptance дополнен загрузкой реального dual-port adapter с Laravel connection
и DatabaseTransactionsManager (outer commit, nested rollback, два соединения, space id отличается от connection name).

Remediation code/probe bundle: `artifacts/design-remediation-2026-09-27-round2/authored-code-sha256.json`, SHA-256 `cfd57bb6d71595ac9ff9c399c7472902990d13b6f9c29cda76574e97700c1d36`. Проверить hashes перед использованием; digest связывает code/ и worked examples с finished design fingerprint.
