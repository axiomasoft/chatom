# P01 — примеры и скелеты (готовы к вставке)

Нормативное приложение к `research/P01-design.md`. «Скелет» = структура и ядро алгоритма
обязательны; имена приватных функций и форматирование можно менять, поведение и формат выходов — нет.
Везде `declare(strict_types=1);`, стиль — Pint preset `laravel` проекта.

## 1 Корневой `composer.json` (P01.1) — before → after

```diff
-        "php": "^8.3",
+        "php": "^8.4",
@@ require-dev
-        "pestphp/pest": "^4.0",
-        "orchestra/testbench": "^9.0|^10.0|^11.0",
-        "phpstan/phpstan": "^2.0",
-        "larastan/larastan": "^3.0",
-        "pestphp/pest-plugin-type-coverage": "^4.0"
+        "pestphp/pest": "^5.0",
+        "orchestra/testbench": "^10.12|^11.3",
+        "phpstan/phpstan": "^2.2.14",
+        "larastan/larastan": "^3.12",
+        "pestphp/pest-plugin-type-coverage": "^5.0"
@@ scripts
+        "analyse:baseline-guard": "@php scripts/phpstan-baseline-guard.php",
```
`laravel/pint`, `rector/rector`, `opis/json-schema` — без изменений. `require` (chatom-пакеты `^0.5`) — без изменений.

## 2 `packages/<p>/composer.json` constraints (P01.1), все 9 пакетов с `src/`

```diff
-        "php": "^8.3",
+        "php": "^8.4",
-        "illuminate/contracts": "^11.0|^12.0|^13.0",
+        "illuminate/contracts": "^12.0|^13.0",
```
То же для каждого ключа `illuminate/*`. `symfony/process ^7.0` (voice) и chatom-зависимости — без изменений.
Проверка: `grep -h '"illuminate/' packages/*/composer.json | grep -c '\^11'` → `0`.

## 3 `phpstan.neon` (P01.1)

```neon
includes:
    - vendor/larastan/larastan/extension.neon
    - phpstan-baseline.neon

parameters:
    paths:
        - packages/attachments/src
        - packages/core/src
        - packages/delivery/src
        - packages/forum/src
        - packages/poll/src
        - packages/presence/src
        - packages/push/src
        - packages/search/src
        - packages/voice/src

    level: 6
    # … остальное (checkModelProperties, checkPhpDocMissingReturn,
    # reportUnmatchedIgnoredErrors, ignoreErrors HasChatomPanel с комментариями) — без изменений
```
Порядок: сначала paths, затем `--generate-baseline` (при отсутствующем файле include временно убрать
или создать пустой `parameters: {ignoreErrors: []}`), затем вернуть include.

## 4 `scripts/phpstan-baseline-guard.php` (P01.1) — полный

```php
<?php

declare(strict_types=1);

/**
 * PHPStan baseline no-growth guard: the committed baseline may only shrink.
 * Key = path + identifier + message; value = count. New key or higher count fails.
 *
 * Usage: php scripts/phpstan-baseline-guard.php [--base=<git-ref>] [--baseline=<path>] [--baseline-base-file=<path>]
 */

$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';

use Nette\Neon\Neon;

$options = getopt('', ['base::', 'baseline::', 'baseline-base-file::']);
$baselinePath = $options['baseline'] ?? 'phpstan-baseline.neon';

/** @return array<string, int> */
function baselineKeys(string $neon): array
{
    if (trim($neon) === '') {
        return [];
    }

    $decoded = Neon::decode($neon);
    $entries = $decoded['parameters']['ignoreErrors'] ?? [];
    $keys = [];

    foreach ($entries as $entry) {
        $message = $entry['message'] ?? $entry['rawMessage'] ?? '';
        $key = ($entry['path'] ?? '-')."\t".($entry['identifier'] ?? '-')."\t".$message;
        $keys[$key] = ($keys[$key] ?? 0) + (int) ($entry['count'] ?? 1);
    }

    ksort($keys);

    return $keys;
}

function baseRef(array $options): string
{
    if (isset($options['base'])) {
        return (string) $options['base'];
    }

    $mergeBase = trim((string) shell_exec('git merge-base HEAD origin/main 2>/dev/null'));

    return $mergeBase !== '' ? $mergeBase : 'main';
}

$head = baselineKeys((string) @file_get_contents($root.'/'.$baselinePath));

if (isset($options['baseline-base-file'])) {
    $baseNeon = (string) @file_get_contents((string) $options['baseline-base-file']);
} else {
    $ref = baseRef($options);
    $baseNeon = (string) shell_exec('git -C '.escapeshellarg($root).' show '.escapeshellarg($ref.':'.$baselinePath).' 2>/dev/null');
}

$base = baselineKeys($baseNeon);
$violations = [];

foreach ($head as $key => $count) {
    $before = $base[$key] ?? 0;

    if ($count > $before) {
        $violations[] = sprintf('+%d %s', $count - $before, str_replace("\t", ' ', $key));
    }
}

if ($violations !== []) {
    fwrite(STDERR, "PHPStan baseline grew (baseline may only shrink):\n".implode("\n", $violations)."\n");
    exit(1);
}

fwrite(STDOUT, sprintf("OK baseline entries=%d (base=%d)\n", count($head), count($base)));
exit(0);
```
`nette/neon` приходит транзитивно с PHPStan (phar) **не всегда** — `VERIFY-AT-EXEC`:
`PHP84 php -r 'require "vendor/autoload.php"; var_dump(class_exists(Nette\Neon\Neon::class));'`.
`false` → добавить `"nette/neon": "^3.4"` в корневой `require-dev` (не парсить NEON регэкспами).

## 5 Секция негативного контроля (шаблон для `scripts/test-quality-sensitivity.sh`)

```bash
# GATE-PHPSTAN-BASELINE — the baseline guard must redden on growth and pass on shrink
copy="$TMP/phpstan-baseline"
mkdir -p "$copy"
cp "$ROOT/phpstan-baseline.neon" "$copy/base.neon"
php -r '$n=file_get_contents($argv[1]); echo preg_replace("/count: (\d+)/", "count: 99", $n, 1);' "$copy/base.neon" > "$copy/grown.neon"
if php "$ROOT/scripts/phpstan-baseline-guard.php" --baseline="${copy#"$ROOT"/}/grown.neon" --baseline-base-file="$copy/base.neon" >/dev/null 2>&1; then
  fail "GATE-PHPSTAN-BASELINE accepted a grown count"
fi
log "GATE-PHPSTAN-BASELINE reddens on grown count"
```
Для `--baseline` путь относительный от `$ROOT` → временную копию класть под `$ROOT/var/` (как
`$ARTIFACT`), либо guard принимает абсолютный путь (если начинается с `/`, не префиксовать `$root`) —
реализовать второе. Аналогично: секции `GATE-OWNERSHIP`, `GATE-GOLDEN`, `GATE-DB-KNOWN-RED`,
`GATE-SUPPORT-MATRIX` — «мутировать копию → команда гейта → ожидать exit≠0 → `log`».

## 6 Каркас тестов пакета (P01.2)

### 6.1 Подстановки

| p | `{Ns}` тестов | Провайдеры `testbench.yaml` | config-ключ | миграции | routes |
|:--|:--|:--|:--|:--|:--|
| core | `Chatom\Core\Tests` | `Chatom\ChatomServiceProvider` | `chatom` | да | да |
| attachments | `Chatom\Attachments\Tests` | core + `Chatom\Attachments\AttachmentsServiceProvider` | — | да | да |
| delivery | `Chatom\Delivery\Tests` | core + `Chatom\Delivery\DeliveryServiceProvider` | — | да | — |
| forum | `Chatom\Forum\Tests` | core + `Chatom\Forum\ForumServiceProvider` | `forum` | да | да |
| poll | `Chatom\Poll\Tests` | core + `Chatom\Poll\PollServiceProvider` | — | да | — |
| presence | `Chatom\Presence\Tests` | core + `Chatom\Presence\Package\PresenceServiceProvider` | — | — | да |
| push | `Chatom\Push\Tests` | core + `Chatom\Push\PushServiceProvider` | — | — | — |
| search | `Chatom\Search\Tests` | core + `Chatom\Search\SearchServiceProvider` | — | — | да |
| voice | `Chatom\Voice\Tests` | core + attachments + `Chatom\Voice\VoiceServiceProvider` | `voice` | — | — |

### 6.2 `packages/poll/tests/TestCase.php`

```php
<?php

declare(strict_types=1);

namespace Chatom\Poll\Tests;

use Orchestra\Testbench\Concerns\WithWorkbench;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use WithWorkbench;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
    }
}
```
voice дополнительно (как корень `tests/TestCase.php:9,17,100`): `$app->bind(\Chatom\Contracts\Attachments\AttachmentProbe::class, \Chatom\Voice\Testing\FakeAttachmentProbe::class);` — fake уже в `packages/voice/src/Testing/`, копировать не нужно. Это не обходка: корень делает то же.

### 6.3 `packages/poll/tests/Pest.php`

```php
<?php

declare(strict_types=1);

use Chatom\Poll\Tests\TestCase;

uses(TestCase::class)->in('Feature');
```

## 7 `packages/poll/composer.json` после P01.1+P01.2 (эталон; P01.3 добавит `extra.chatom.owns`)

```json
{
    "name": "chatom/poll",
    "…": "поля name/description/type/license/authors/homepage/support — без изменений",
    "require": {
        "php": "^8.4",
        "axioma-studio/chatom": "^0.5",
        "illuminate/contracts": "^12.0|^13.0",
        "illuminate/database": "^12.0|^13.0",
        "illuminate/support": "^12.0|^13.0"
    },
    "require-dev": {
        "orchestra/testbench": "^10.12|^11.3",
        "pestphp/pest": "^5.0",
        "shipmonk/composer-dependency-analyser": "^1.8"
    },
    "autoload": { "psr-4": { "Chatom\\Poll\\": "src/" } },
    "autoload-dev": { "psr-4": { "Chatom\\Poll\\Tests\\": "tests/" } },
    "repositories": [
        {
            "type": "path",
            "url": "../*",
            "options": {
                "symlink": true,
                "versions": {
                    "axioma-studio/chatom": "0.5.0",
                    "axioma-studio/chatom-attachments": "0.5.0",
                    "axioma-studio/chatom-delivery": "0.5.0",
                    "axioma-studio/chatom-presence": "0.5.0",
                    "axioma-studio/chatom-search": "0.5.0",
                    "axioma-studio/chatom-push": "0.5.0",
                    "axioma-studio/chatom-full": "0.5.0",
                    "chatom/poll": "0.5.0",
                    "chatom/forum": "0.5.0",
                    "chatom/voice": "0.5.0"
                }
            }
        }
    ],
    "scripts": {
        "test": "@php -d memory_limit=1G vendor/bin/pest",
        "deps": "vendor/bin/composer-dependency-analyser --config=composer-dependency-analyser.php"
    },
    "config": { "sort-packages": true, "allow-plugins": { "pestphp/pest-plugin": true } },
    "extra": { "laravel": { "providers": ["Chatom\\Poll\\PollServiceProvider"] } }
}
```
Блок `repositories` одинаков во всех 9 пакетах (копия, те же `versions`, что в корне).

## 8 `phpunit.xml` и `testbench.yaml` пакета

```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
         bootstrap="vendor/autoload.php" colors="true" executionOrder="random"
         failOnWarning="true" failOnRisky="true" failOnEmptyTestSuite="true"
         beStrictAboutOutputDuringTests="true" cacheDirectory=".phpunit.cache">
    <testsuites>
        <testsuite name="Feature"><directory>tests/Feature</directory></testsuite>
    </testsuites>
    <source><include><directory>src</directory></include></source>
    <php>
        <env name="APP_ENV" value="testing" force="true"/>
        <env name="DB_CONNECTION" value="sqlite"/>
        <env name="DB_DATABASE" value=":memory:"/>
    </php>
</phpunit>
```

```yaml
# packages/poll/testbench.yaml
providers:
  - Chatom\ChatomServiceProvider
  - Chatom\Poll\PollServiceProvider
```

## 9 `packages/poll/tests/Feature/BootTest.php`

```php
<?php

declare(strict_types=1);

use Chatom\Poll\PollServiceProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

it('registers the package provider', function (): void {
    expect(app()->getProviders(PollServiceProvider::class))->not->toBeEmpty();
});

it('runs the package migrations on a fresh database', function (): void {
    expect(Artisan::call('migrate:fresh'))->toBe(0)
        ->and(Schema::hasTable('chatom_poll_extensions'))->toBeTrue()
        ->and(Schema::hasTable('chatom_poll_votes'))->toBeTrue();
});
```
Ассерты по пакету: таблицы — из `research/P01-design.md §3.2` (для forum достаточно `chatom_forum_topics`
и `forum_channels`); config — `expect(config('forum'))->toBeArray()`; routes —
`expect(Route::has('chatom.forum.topics.index'))->toBeTrue()` (первое имя пакета из §3.3); push —
только провайдер.

## 10 Корневой `composer test:packages` (P01.2)

```json
"test:packages": "bash scripts/test-packages.sh"
```
```bash
#!/usr/bin/env bash
# Install and test every package in isolation (own vendor, path repos to siblings).
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
for dir in "$ROOT"/packages/*/; do
  [ -d "$dir/src" ] || continue
  p="$(basename "$dir")"
  printf '[packages] %s\n' "$p"
  (cd "$dir" && composer update --no-interaction --no-progress -q && composer test && composer deps)
done
```
(`scripts/test-packages.sh` — добавить в Files P01.2.)

## 11 `extra.chatom.owns` — дословно для 9 пакетов (P01.3)

```json
"core": {
  "namespaces": ["Chatom\\"],
  "tables": ["chatom_audit_records", "chatom_channels", "chatom_members", "chatom_mentions", "chatom_messages", "chatom_pins", "chatom_reactions", "chatom_receipts"],
  "config": ["chatom"],
  "publish-tags": ["chatom-config", "chatom-migrations"],
  "commands": ["chatom:install", "chatom:make-extension", "chatom:make-panel", "chatom:panel:migrations", "chatom:prune", "chatom:doctor", "chatom:backfill-message-positions", "chatom:repair", "chatom:restore-rehearse"],
  "routes": ["chatom.channels.index", "chatom.channels.store", "chatom.channels.show", "chatom.channels.update", "chatom.channels.destroy", "chatom.channels.archive", "chatom.channels.unarchive", "chatom.channels.recovery", "chatom.channels.pins", "chatom.channels.members.*", "chatom.messages.*", "chatom.mentions.*", "chatom.reactions.*", "chatom.extensions.*", "chatom.pins.*", "chatom.reads.*"],
  "event-types": ["message.*", "channel.*", "member.*", "reaction.*", "extension.*", "viewer.*", "presence.*", "typing.*"],
  "npm": ["@chatom/client", "@chatom/vue", "@chatom/react", "@chatom/widget"]
},
"attachments": { "namespaces": ["Chatom\\Attachments\\"], "tables": ["chatom_attachments"], "publish-tags": ["chatom-attachments-migrations"], "commands": ["chatom:attachments:*"], "routes": ["chatom.channels.attachments"] },
"delivery":    { "namespaces": ["Chatom\\Delivery\\"], "tables": ["chatom_outbox", "chatom_webhook_deliveries", "chatom_webhook_endpoints"], "publish-tags": ["chatom-delivery-migrations"], "commands": ["chatom:relay", "chatom:redrive"] },
"forum":       { "namespaces": ["Chatom\\Forum\\"], "tables": ["chatom_forum_*", "forum_*"], "config": ["forum"], "commands": ["chatom:forum:*"], "routes": ["chatom.forum.*"], "npm": ["@chatom/forum"] },
"poll":        { "namespaces": ["Chatom\\Poll\\"], "tables": ["chatom_poll_*"], "npm": ["@chatom/poll"] },
"presence":    { "namespaces": ["Chatom\\Presence\\"], "routes": ["chatom.presence.*", "chatom.typing.*"] },
"push":        { "namespaces": ["Chatom\\Push\\"] },
"search":      { "namespaces": ["Chatom\\Search\\"], "routes": ["chatom.channels.search"] },
"voice":       { "namespaces": ["Chatom\\Voice\\"], "config": ["voice"], "npm": ["@chatom/voice"] }
```
В manifest: `"extra": { "laravel": {…}, "chatom": { "owns": { … } } }`. Пустые категории не писать.
Корневой `composer.json`: `"extra": { "chatom": { "unowned_allowed": { "npm": ["playground"] } } }`.

Семантика: glob `*` = любой суффикс; владелец объекта = декларация с самым длинным
совпавшим литеральным префиксом (longest-prefix-wins). Overlap-ошибка = две декларации разных
пакетов с одинаковым литеральным префиксом (после отбрасывания `*`) либо один и тот же точный объект.
Проверка на эталоне: `chatom.channels.search` — точное у search длиннее, чем любое core-правило ✓;
`Chatom\Presence\ArrayPresenceStore` (в core) → владелец по префиксу — presence, найден в core → нарушение ✓.

## 12 `OwnershipRegistry` (P01.3) — скелет

```php
final class OwnershipRegistry
{
    /** @param array<string, array<string, list<string>>> $declarations package => kind => patterns */
    private function __construct(private readonly string $root, private readonly array $declarations) {}

    public static function fromRoot(string $root): self; // читает packages/*/composer.json extra.chatom.owns

    /** @return list<array{kind:string, object:string, found_in:string}> */
    public function staticFacts(): array;
    // namespaces: git ls-files 'packages/*/src/*.php' → первый `namespace X;` + short class name → FQCN; found_in = пакет по пути
    // config: packages/<p>/config/*.php → basename; + второй аргумент mergeConfigFrom(…, 'key') литералом
    // publish-tags: regex `publishes\(\[.*?\],\s*'([a-z0-9-]+)'\)` (флаг s) по src
    // commands: `$signature = '([^\s']+)` и `#[AsCommand(name: '…')]`
    // npm: clients/*/package.json name; found_in = владелец по декларации (npm не имеет «пути пакета» до P02.7)

    /** @param array<string, list<string>> $runtimeTables package => tables (из Testbench-прогона миграций) */
    /** @param list<array{name:string, package:string}> $runtimeRoutes */
    public function violations(array $runtimeTables, array $runtimeRoutes, array $runtimeEvents): OwnershipReport;
    // owner(kind, object) = longest-prefix-wins по декларациям; null → «unowned»
    // нарушение: owner === null (кроме unowned_allowed) | owner !== found_in

    public function overlaps(): array; // пары деклараций с одинаковым литеральным префиксом
}
```
Runtime-часть — в `OwnershipGateTest.php` (Pest, `uses(\Chatom\Tests\TestCase::class)`): таблицы — как
`artifacts/P01-design/FactsDumpTest.php` (миграции по пакетам, diff `Schema::getTableListing()`, срезать
префикс `main.`, исключить `migrations`); маршруты — `Route::getRoutes()` + файл контроллера → пакет;
events — `EventFamilyRegistry::all()`, found_in = `core`.
`OwnershipReport::compare(array $baseline)` → `new`, `stale`, `unresolvedDelta`; тест падает, если
хоть одно непусто или `overlaps()` непусто.

Формат baseline:
```json
{
  "schema": "chatom-ownership-baseline/v1",
  "unresolved_count": 0,
  "violations": [
    { "kind": "namespace", "object": "Chatom\\Broadcasting\\BroadcastDomainEvents", "found_in": "delivery", "declared_by": "core" },
    { "kind": "namespace", "object": "Chatom\\Presence\\ArrayPresenceStore", "found_in": "core", "declared_by": "presence" }
  ]
}
```
(полный эталон — 37 строк `artifacts/P01-design/foreign-namespace.txt`; сортировка по kind, object).

## 13 Фикстуры ownership (P01.3)

```
tests/Arch/fixtures/ownership/foreign-namespace/packages/core/composer.json   # owns Chatom\
tests/Arch/fixtures/ownership/foreign-namespace/packages/poll/composer.json   # owns Chatom\Poll\
tests/Arch/fixtures/ownership/foreign-namespace/packages/poll/src/X.php       # namespace Chatom\Services; final class X {}
→ ожидание: violations().new == [namespace Chatom\Services\X found_in=poll declared_by=core]

double-table/: core owns tables ["chatom_x"], poll owns ["chatom_x"] → overlaps() непусто
stale-baseline/: дерево без нарушений + baseline с 1 записью → stale непусто
undeclared-command/: packages/poll/src/C.php с `protected $signature = 'chatom:orphan';`, никто не владеет `chatom:orphan` → unowned
```
Фикстуры — только статические kinds (без runtime). Каждая — отдельный `test('negative control: …')`.

## 14 `GoldenNormalizer` — правила и worked examples (P01.5)

Правила (в порядке применения, рекурсивно):
1. Объект → ключи отсортированы (`ksort`), список → порядок сохранён (кроме путей из `manifest.json.unordered_paths` — сортировка по JSON-представлению элемента).
2. Строка, совпадающая с UUID (`/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i`) или ULID (`/^[0-9A-HJKMNP-TV-Z]{26}$/`), или целое в поле `id`/`*_id`/`*Id` → `<id:N>`; N — порядок первого появления значения в документе (обход в глубину по отсортированным ключам).
3. ISO-8601 (`/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}/`) → `<ts>`; целое ≥ 10^12 в поле `*_at`/`*At`/`time`/`ts` → `<ts>`.
4. Поля `signature`, `token`, `secret`, `etag`, `cursor`, `next_cursor`, `prev_cursor` и строки `/^[0-9a-f]{40,}$/` → `<secret>`.
5. Rename-map: сначала применяется к **ожидаемому** документу (`golden.php apply-map`), нормализатор карту не применяет к фактическому выходу.

Worked example (вход → выход):
```json
{"data":{"id":"0192f0c1-7a4b-7c2d-8e9f-0123456789ab","channel_id":"0192f0c1-7a4b-7c2d-8e9f-aaaaaaaaaaaa","created_at":"2026-09-26T10:00:00.000000Z","author":{"id":"0192f0c1-7a4b-7c2d-8e9f-0123456789ab"}},"meta":{"next_cursor":"eyJwIjoxfQ"}}
```
```json
{"data":{"author":{"id":"<id:1>"},"channel_id":"<id:2>","created_at":"<ts>","id":"<id:1>"},"meta":{"next_cursor":"<secret>"}}
```
(`author.id` встречается раньше `channel_id` при обходе по отсортированным ключам → `<id:1>`; тот же uuid в `data.id` → тоже `<id:1>`.)

## 15 `GoldenWorld` (P01.5) — сид

`Carbon::setTestNow('2026-01-01 00:00:00')`; акторы `alice` (`fakeId('alice')`), `bob`, `carol`
через header-resolver (как `tests/Feature/ErrorContractTest.php:73-110`); канал `general` (alice owner,
bob member), канал `private` (только carol); 3 сообщения alice/bob/alice, реакция bob на #1, pin #2,
read alice до #2; forum: категория, тег, топик alice с 2 ответами. Все сущности создаются через
сервисы (`ChannelService`, `MessageService` …), не прямыми insert — golden фиксирует поведение.

## 16 `tests/Golden/manifest.json`

```json
{
  "schema": "chatom-golden-manifest/v1",
  "rest": { "exempt": {} },
  "events": { "exempt": { "message.sending": "in_process: not a wire event" }, "synthetic": ["viewer.read", "viewer.extension_state", "presence.changed", "typing.started", "typing.stopped"] },
  "unordered_paths": [],
  "driver_coercions": []
}
```

## 17 PG schema dump SQL (P01.5)

```sql
select table_name, column_name, data_type, is_nullable,
       regexp_replace(coalesce(column_default, ''), '_seq''::regclass', '_seq''', 'g') as column_default
from information_schema.columns where table_schema = 'public' and table_name <> 'migrations'
order by table_name, column_name;

select tablename, indexname, indexdef from pg_indexes
where schemaname = 'public' and tablename <> 'migrations' order by tablename, indexname;

select tc.table_name, tc.constraint_name, tc.constraint_type,
       string_agg(kcu.column_name, ',' order by kcu.ordinal_position) as columns
from information_schema.table_constraints tc
left join information_schema.key_column_usage kcu
  on kcu.constraint_name = tc.constraint_name and kcu.table_schema = tc.table_schema
where tc.table_schema = 'public' and tc.table_name <> 'migrations'
group by tc.table_name, tc.constraint_name, tc.constraint_type
order by tc.table_name, tc.constraint_name;
```
Результат → `{"columns":[…],"indexes":[…],"constraints":[…]}` → `tests/Golden/schema/pgsql-default.json`.

## 18 `scripts/golden.php` (P01.5) — команды

- `php scripts/golden.php apply-map [--map=tests/Golden/rename-map.json]` — для каждого файла
  `tests/Golden/**/*.json`: переименовать ключи по `keys`, строковые значения по `values`,
  `table_name`/`tablename` по `tables`, `column_name`/колонки в `indexdef` по `columns`; файлы
  `rest/<route>.*.json` → по `routes`, `events/<type>.json` → по `event_types`; manifest — тоже.
  Выводит `applied <entry> <count>` на запись карты.
- `php scripts/golden.php check-map` — dry-run apply-map; запись с `count=0` → exit 1.
- `update` не реализуется в скрипте: `composer golden:update` = `CHATOM_GOLDEN_UPDATE=1 vendor/bin/pest --testsuite=Golden`.

## 19 `scripts/check-affected.sh` (P01.5) — полный

```bash
#!/usr/bin/env bash
# Run only the checks affected by the current change set (fast loop for executors).
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"
BASE=""; DRY=0
while [ $# -gt 0 ]; do
  case "$1" in
    --base) BASE="$2"; shift 2 ;;
    --dry-run) DRY=1; shift ;;
    *) echo "unknown arg $1" >&2; exit 2 ;;
  esac
done
[ -n "$BASE" ] || BASE="$(git merge-base HEAD main)"
mapfile -t CHANGED < <( { git diff --name-only "$BASE"; git status --porcelain | awk '{print $NF}'; } | sort -u)

declare -A PKG=()
ROOT_SUITE=0; JS=0; DOCS=0
dependents() { # packages whose composer.json requires the given package name
  local name; name="$(jq -r .name "packages/$1/composer.json")"
  for d in packages/*/; do
    [ -d "$d/src" ] || continue
    jq -e --arg n "$name" '.require[$n] != null' "$d/composer.json" >/dev/null && basename "$d"
  done
}
for f in "${CHANGED[@]}"; do
  case "$f" in
    packages/*/*) p="$(echo "$f" | cut -d/ -f2)"; [ -d "packages/$p/src" ] || continue
                  PKG[$p]=1; ROOT_SUITE=1
                  for dep in $(dependents "$p"); do PKG[$dep]=1; done ;;
    tests/*|phpunit.xml|composer.json|phpstan.neon|phpstan-baseline.neon) ROOT_SUITE=1 ;;
    clients/*) JS=1 ;;
    docs/*) DOCS=1 ;;
  esac
done

CMDS=("composer analyse" "php scripts/phpstan-baseline-guard.php" "vendor/bin/pest tests/Arch")
for p in $(printf '%s\n' "${!PKG[@]}" | sort); do CMDS+=("(cd packages/$p && composer test && composer deps)"); done
[ "$ROOT_SUITE" = 1 ] && CMDS+=("composer test")
[ "$JS" = 1 ] && CMDS+=("bash scripts/check-clients.sh")
[ "$DOCS" = 1 ] && CMDS+=("php scripts/docs-claim-gate.php" "php scripts/support-matrix-gate.php")

for c in "${CMDS[@]}"; do
  echo "$c"
  [ "$DRY" = 1 ] || bash -c "$c"
done
```
(`support-matrix-gate.php` появляется в P01.4; до этого строка печатается, но в `--dry-run` не исполняется —
P01.5 проверяет только `--dry-run`.)

## 20 `docs/support-matrix.json` (P01.4)

```json
{
  "schema": "chatom-support-matrix/v1",
  "php": ["8.4", "8.5"],
  "laravel": ["12", "13"],
  "testbench": { "12": "^10.12", "13": "^11.3" },
  "databases": {
    "pgsql": { "versions": ["17", "18"], "tier": "primary" },
    "mysql": { "versions": ["8.4", "9.7"], "tier": "supported" },
    "sqlite": { "min": "3.45", "tier": "dev-only" },
    "mariadb": { "tier": "unsupported" }
  },
  "node": ["22", "24"]
}
```

## 21 `scripts/support-matrix-gate.php` (P01.4) — проверки

- manifests: для корня и `packages/*/composer.json` (кроме `full`) — `require.php` == `"^" . php[0]`;
  каждый `illuminate/*` == `"^12.0|^13.0"` (строка собирается из `laravel`).
- workflow: `Symfony\Component\Yaml\Yaml::parseFile('.github/workflows/ci.yml')`:
  `jobs.test.strategy.matrix.php` == php; `jobs.test.strategy.matrix.laravel` == `["12.*","13.*"]`;
  `jobs.test-postgres.strategy.matrix.postgres` == pgsql.versions; `jobs.test-mysql.strategy.matrix.mysql` == mysql.versions;
  во всём файле нет `php-version: '8.3'`, `postgres:16`, `node-version: '20'`.
- consumer: `tests/Consumer/matrix.json` — ни одного `php` вне матрицы, ни одного `laravel` вне матрицы.
- docs: по `docs/**/*.md` (кроме `docs/node_modules`) regex-ы
  `/PHP\s*8\.[0-3]\b/`, `/Laravel\s*1[01]\b/`, `/PostgreSQL\s*1[0-6]\b/`, `/MySQL\s*[5-8]\.[0-3]\b/` → нарушение с `file:line`;
  `/MariaDB/i` допустим только если в той же строке `/not supported|unsupported|не поддерживается/i`.
- `negative`: на временных копиях: (1) matrix `php: ["8.3","8.4"]` → fail manifests; (2) ci.yml без `9.7` → fail workflow;
  (3) md-строка «Chatom supports MariaDB» → fail docs. Все три обязаны упасть, иначе exit 1.

## 22 `TestDatabaseGuard` — mysql (P01.4), diff по смыслу

```diff
+    public const PGSQL_ONLY_REASON = 'PostgreSQL-only proof (independent backend sessions / pg-specific SQL); not applicable on this driver.';
-    private const ALLOWED_HOSTS = ['127.0.0.1', 'localhost', '::1', 'pgsql', 'postgres'];
+    private const ALLOWED_HOSTS = ['127.0.0.1', 'localhost', '::1', 'pgsql', 'postgres', 'mysql'];
+    /** @var list<string> */
+    private const MYSQL_SYSTEM_DATABASES = ['mysql', 'information_schema', 'performance_schema', 'sys'];
+
+    public static function isMysqlProfile(): bool { return self::envValue('DB_CONNECTION') === 'mysql'; }

 connectionConfigFromEnvironment():
+        if (self::isMysqlProfile()) {
+            return [
+                'driver' => 'mysql', 'host' => env DB_HOST ?: '127.0.0.1', 'port' => (int) (env DB_PORT ?: '3306'),
+                'database' => env DB_DATABASE ?: 'chatom_test', 'username' => env DB_USERNAME ?: 'root',
+                'password' => env DB_PASSWORD, 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
+                'prefix' => '', 'strict' => true, 'engine' => 'InnoDB',
+            ];
+        }

 assertConfiguredIdentity(): driver ∈ {pgsql, mysql}; системные БД — объединение списков.
 probeLiveIdentity(): mysql → `select database()`, `select version()`, `select connection_id()`.
 connect(): mysql → DSN `mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4`.
```
`tests/TestCase.php:117-121` (`databaseConnection()`): условие `=== 'pgsql'` → `in_array(…, ['pgsql','mysql'])`.
Тесты с `SQLITE_SKIP_REASON`, требующие именно PG: skip-условие `! TestDatabaseGuard::isPostgresProfile()` уже
отсекает MySQL — проверить `grep -rn "isPostgresProfile\|SQLITE_SKIP_REASON" tests | wc -l` и что skip-причина
на MySQL читается: для них использовать `PGSQL_ONLY_REASON`.

## 23 `.github/workflows/ci.yml` (P01.4) — целевые изменения по jobs

Сохранить: `on`, `permissions`, `concurrency`, шаги cache composer. Изменения:

```yaml
  lint:            # + fetch-depth: 0 в checkout; + шаги:
      - run: php scripts/phpstan-baseline-guard.php --base=origin/${{ github.base_ref || 'main' }}
      - run: composer test:ownership
      - run: php scripts/support-matrix-gate.php && php scripts/support-matrix-gate.php negative
      # Node: node-version '24', без cache для clients; clients: `npm install --no-audit --no-fund` вместо `npm ci`

  test:
    name: PHP ${{ matrix.php }} · Laravel ${{ matrix.laravel }} (SQLite)
    strategy:
      fail-fast: false
      matrix:
        php: ['8.4', '8.5']
        laravel: ['12.*', '13.*']
        include:
          - { laravel: '12.*', testbench: '^10.12' }
          - { laravel: '13.*', testbench: '^11.3' }

  packages:
    name: Package ${{ matrix.package }} (isolated)
    runs-on: ubuntu-latest
    strategy: { fail-fast: false, matrix: { package: [attachments, core, delivery, forum, poll, presence, push, search, voice] } }
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with: { php-version: '8.4', extensions: 'dom, mbstring, pdo_sqlite, sqlite3', coverage: none, tools: 'composer:v2' }
      - working-directory: packages/${{ matrix.package }}
        run: composer update --prefer-dist --no-interaction --no-progress && composer test && composer deps

  test-postgres:
    name: PHP 8.4 · Postgres ${{ matrix.postgres }}
    runs-on: ubuntu-latest
    strategy: { fail-fast: false, matrix: { postgres: ['17', '18'] } }
    services:
      postgres:
        image: postgres:${{ matrix.postgres }}
        env: { POSTGRES_DB: chatom_ci_test, POSTGRES_USER: chatom, POSTGRES_PASSWORD: secret }
        ports: ['5432:5432']
        options: >-
          --health-cmd "pg_isready -U chatom -d chatom_ci_test"
          --health-interval 5s --health-timeout 5s --health-retries 20
    env: { DB_CONNECTION: pgsql, DB_HOST: 127.0.0.1, DB_PORT: 5432, DB_DATABASE: chatom_ci_test, DB_USERNAME: chatom, DB_PASSWORD: secret }
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with: { php-version: '8.4', extensions: 'dom, mbstring, pdo_sqlite, pdo_pgsql, pdo_mysql', coverage: none, tools: 'composer:v2' }
      - run: composer install --prefer-dist --no-interaction --no-progress
      - name: Verify actual test database before every DB suite
        run: php scripts/db-preflight.php
      - run: php -d memory_limit=1G vendor/bin/pest
      - run: php scripts/db-preflight.php && php -d memory_limit=1G vendor/bin/pest --testsuite=Golden
      # Existing named-DB/concurrency/regression steps follow the same rule:
      # their exact DB_* override is applied to BOTH preflight and suite in the same run block.

  test-mysql:
    name: PHP 8.4 · MySQL ${{ matrix.mysql }} (known-red catalog)
    runs-on: ubuntu-latest
    strategy: { fail-fast: false, matrix: { mysql: ['8.4', '9.7'] } }
    services:
      mysql:
        image: mysql:${{ matrix.mysql }}
        env: { MYSQL_ROOT_PASSWORD: secret, MYSQL_DATABASE: chatom_ci_test, MYSQL_USER: chatom, MYSQL_PASSWORD: secret }
        ports: ['3306:3306']
        options: >-
          --health-cmd "mysqladmin ping -h 127.0.0.1 -uchatom -psecret"
          --health-interval 10s --health-timeout 5s --health-retries 10
    env: { DB_CONNECTION: mysql, DB_HOST: 127.0.0.1, DB_PORT: 3306, DB_DATABASE: chatom_ci_test, DB_USERNAME: chatom, DB_PASSWORD: secret }
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with: { php-version: '8.4', extensions: 'dom, mbstring, pdo_sqlite, pdo_pgsql, pdo_mysql', coverage: none, tools: 'composer:v2' }
      - run: composer install --prefer-dist --no-interaction --no-progress
      - name: Verify actual test database before suite (failure must not be suppressed)
        run: php scripts/db-preflight.php
      - run: mkdir -p var && (php -d memory_limit=1G vendor/bin/pest --log-junit=var/mysql-junit.xml || true)
      - run: php scripts/db-known-red.php --junit=var/mysql-junit.xml --catalog=tests/Support/db-known-red/mysql.json --version=${{ matrix.mysql }}

  consumer-install-floor:   # строки: cell-php84-l12-sqlite-core (php 8.4, laravel 12)
  consumer-upgrade:         # php '8.3' → '8.4' (laravel 12 строка сохраняется)
  consumer-install-postgres:# image postgres:18
  js:
    name: JS clients (Node ${{ matrix.node }})
    runs-on: ubuntu-latest
    strategy: { matrix: { node: ['22', '24'] } }
    steps:
      - uses: actions/checkout@v4
      - uses: actions/setup-node@v4
        with: { node-version: '${{ matrix.node }}' }
      - run: bash scripts/check-clients.sh

  quality-mutation:         # только если P00.1 подтвердил E9:
      - run: >-
          php -d memory_limit=2G vendor/bin/pest --mutate --parallel --covered-only --min=0
          --class=Chatom\\Services\\ChannelTypes --class=Chatom\\Pipeline\\Pipes
          --class=Chatom\\Http\\Resources --class=Chatom\\Services\\Extensions
      # (= 4 `source.directories` из tools/quality/infection.json5; каталог tools/quality из job убрать)
```
Строки `…` = без изменений относительно текущего job. Удаляются: матрица 8.3/11.*, `postgres:16`, Node 20.

## 24 `scripts/db-known-red.php` (P01.4) — скелет

```php
// Usage: php scripts/db-known-red.php --junit=<file> --catalog=<json> [--version=<v>] [--seed]
// JUnit: <testcase name=… classname=… file=…><failure|error/></testcase>
// id теста = "<file relative to repo>::<name>"
// --seed: пишет каталог {"schema":"chatom-db-known-red/v1","driver":"mysql","entries":[{"test","reason":"TODO","owner":"TODO","versions":[<v>]}]}
//         и exit 0 (разовый шаг; затем reason/owner заполняются по playbook §4 P01.4; "TODO" в каталоге → exit 1 в обычном режиме)
// обычный режим (entries фильтруются по versions ∋ --version):
//   total == 0 → "no tests executed" exit 1
//   failed ∖ catalog → "NEW FAILURE <id>" exit 1
//   catalog ∖ failed → "FIXED, remove from catalog <id>" exit 1
//   иначе → "OK known-red=<n> passed=<m>" exit 0
```

## 25 Remediation DA-04/05: общий исполнимый цикл

Канонические полные файлы: `code/scripts/check-clients.sh` (P01.5 → scripts/check-clients.sh)
и `code/env/Dockerfile` (P01.1 → tools/testing/php/Dockerfile). CI js и check-affected вызывают один скрипт.
Build порядок `client vue poll voice forum react widget playground` обязателен до typecheck/test даже при пустых dist.
DB preflight и изоляция — research/P01-design.md §1; CI PG/MySQL setup-php extensions включают pdo_pgsql,pdo_mysql.

Remediation code/probe bundle: `artifacts/design-remediation-2026-09-27-round2/authored-code-sha256.json`, SHA-256 `cfd57bb6d71595ac9ff9c399c7472902990d13b6f9c29cda76574e97700c1d36`. Проверить hashes перед использованием; digest связывает code/ и worked examples с finished design fingerprint.

## 25 DA05 round2: исполнимый DB entrypoint

Нормативные полные исходники: `code/scripts/db-test-env.sh`, `code/scripts/db-preflight.php`.
P01.1 → future `scripts/db-test-env.sh`, `scripts/db-preflight.php`; P01.4 local/CI и P01.5 golden используют их.
Рецепт setup/health/PHP84/PHP85/cleanup — dossier §1; это функции, не command-string переменные.
Design smoke: `bash plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/design-remediation-2026-09-27-round2/run-proofs.sh`.
PHP85 и новые server versions — execution commitments; не выдавать PHP84 smoke за всю матрицу.
