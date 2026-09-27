# P02 — примеры и скелеты (готовы к вставке)

Нормативное приложение к `research/P02-design.md`. «Скелет» = структура, сигнатуры и ядро
алгоритма обязательны; имена приватных методов и форматирование можно менять, поведение и
формат выходов — нет. Везде `declare(strict_types=1);`, Pint preset проекта. Комментарии —
«почему», без ссылок на план (правило `plan.md` §2); маркер удаления временных швов — в
docblock: `@internal Temporary seam; replaced by the plugin registrar.`

---

## §P02.1-names — таблица замены имён

| Было | Стало |
|:--|:--|
| `axioma-studio/chatom-monorepo` | `axiomasoft/chatom-monorepo` |
| `axioma-studio/chatom` | `axiomasoft/chatom` |
| `axioma-studio/chatom-full` | `axiomasoft/chatom-full` |
| `axioma-studio/chatom-delivery` | `axiomasoft/chatom-delivery` (живёт до P02.3) |
| `axioma-studio/chatom-attachments` | `axiomasoft/chatom-attachments` |
| `axioma-studio/chatom-presence` | `axiomasoft/chatom-presence` |
| `axioma-studio/chatom-search` | `axiomasoft/chatom-search` |
| `axioma-studio/chatom-push` | — (пакет удалён) |
| `chatom/forum` | `axiomasoft/chatom-forum` |
| `chatom/poll` | `axiomasoft/chatom-poll` |
| `chatom/voice` | `axiomasoft/chatom-voice` |
| archive basename `axioma-studio-chatom[-x]` / `chatom-forum` … | `axiomasoft-chatom[-x]` / `axiomasoft-chatom-forum` … |

Скрипт (разово, из корня; не коммитится) `var/p02/P02.1-rename-names.php`:

```php
<?php
declare(strict_types=1);
// Longest keys first so axioma-studio/chatom-full is not clobbered by axioma-studio/chatom.
$map = [
    'axioma-studio/chatom-monorepo' => 'axiomasoft/chatom-monorepo',
    'axioma-studio/chatom-attachments' => 'axiomasoft/chatom-attachments',
    'axioma-studio/chatom-delivery' => 'axiomasoft/chatom-delivery',
    'axioma-studio/chatom-presence' => 'axiomasoft/chatom-presence',
    'axioma-studio/chatom-search' => 'axiomasoft/chatom-search',
    'axioma-studio/chatom-full' => 'axiomasoft/chatom-full',
    'axioma-studio/chatom' => 'axiomasoft/chatom',
    'axioma-studio-chatom' => 'axiomasoft-chatom',
    'chatom/forum' => 'axiomasoft/chatom-forum',
    'chatom/poll' => 'axiomasoft/chatom-poll',
    'chatom/voice' => 'axiomasoft/chatom-voice',
];
exec("git ls-files -- ':!plans' ':!audits' ':!planning' ':!CHANGELOG.md' ':!tests/Consumer/receipts' ':!clients' ':!*.png' ':!*.svg'", $files);
foreach ($files as $file) {
    $code = (string) @file_get_contents($file);
    $new = $code;
    foreach ($map as $old => $to) {
        // Word boundary on the right: chatom/poll must not match chatom/pollster.
        $new = preg_replace('#(?<![A-Za-z0-9_-])'.preg_quote($old, '#').'(?![A-Za-z0-9_/-])#', $to, $new);
    }
    if ($new !== $code) {
        file_put_contents($file, $new);
        echo "names {$file}\n";
    }
}
```
Проверка: `git grep -nE 'axioma-studio|"chatom/(poll|forum|voice)"' -- ':!plans' ':!audits' ':!planning' ':!CHANGELOG.md' ':!tests/Consumer/receipts' ':!clients'` → пусто.
`clients/**` не трогать (P02.7); `tests/Consumer/receipts/*` перегенерируются (шаг 9).

## §P02.1-manifests — manifests после P02.1

Корень `composer.json` (фрагменты, остальное без изменений):
```json
{
    "name": "axiomasoft/chatom-monorepo",
    "require": {
        "php": "^8.4",
        "axiomasoft/chatom": "1.0.0-rc.1",
        "axiomasoft/chatom-full": "1.0.0-rc.1",
        "axiomasoft/chatom-delivery": "1.0.0-rc.1",
        "axiomasoft/chatom-attachments": "1.0.0-rc.1",
        "axiomasoft/chatom-presence": "1.0.0-rc.1",
        "axiomasoft/chatom-search": "1.0.0-rc.1",
        "axiomasoft/chatom-forum": "1.0.0-rc.1",
        "axiomasoft/chatom-poll": "1.0.0-rc.1",
        "axiomasoft/chatom-voice": "1.0.0-rc.1"
    },
    "repositories": [
        {
            "type": "path",
            "url": "packages/*",
            "options": {
                "versions": {
                    "axiomasoft/chatom": "1.0.0-rc.1",
                    "axiomasoft/chatom-full": "1.0.0-rc.1",
                    "axiomasoft/chatom-delivery": "1.0.0-rc.1",
                    "axiomasoft/chatom-attachments": "1.0.0-rc.1",
                    "axiomasoft/chatom-presence": "1.0.0-rc.1",
                    "axiomasoft/chatom-search": "1.0.0-rc.1",
                    "axiomasoft/chatom-forum": "1.0.0-rc.1",
                    "axiomasoft/chatom-poll": "1.0.0-rc.1",
                    "axiomasoft/chatom-voice": "1.0.0-rc.1"
                }
            }
        }
    ],
    "extra": {
        "chatom": {
            "release-version": "1.0.0-rc.1",
            "unowned_allowed": { "npm": ["playground"] }
        }
    }
}
```
Companion (пример `packages/poll/composer.json`, P01.1/P01.2 поля сохраняются):
```diff
-    "name": "chatom/poll",
+    "name": "axiomasoft/chatom-poll",
@@ require
-        "axioma-studio/chatom": "^0.5",
+        "axiomasoft/chatom": "self.version",
@@ repositories[0].options.versions — та же карта, что в корне (9 записей, 1.0.0-rc.1)
+    "minimum-stability": "dev",
+    "prefer-stable": true,
@@ homepage/support (если есть)
+    "homepage": "https://github.com/axiomasoft/chatom",
+    "support": { "issues": "https://github.com/axiomasoft/chatom/issues", "source": "https://github.com/axiomasoft/chatom" },
```
voice: `"axiomasoft/chatom-attachments": "self.version"` вместо `^0.5`. `full`:
```json
{
    "name": "axiomasoft/chatom-full",
    "description": "Batteries-included chatom install: engine, delivery, attachments, and presence.",
    "type": "metapackage",
    "license": "MIT",
    "require": {
        "axiomasoft/chatom": "self.version",
        "axiomasoft/chatom-delivery": "self.version",
        "axiomasoft/chatom-attachments": "self.version",
        "axiomasoft/chatom-presence": "self.version"
    }
}
```
(P02.3 заменит `delivery` на `webhooks` + `broadcasting`, D20.)

`scripts/test-packages.sh` (P01.2) — добавить перед циклом:
```bash
COMPOSER_ROOT_VERSION="$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["extra"]["chatom"]["release-version"];' "$ROOT/composer.json")"
export COMPOSER_ROOT_VERSION
```

## §P02.1-consumer — `scripts/test-consumer-install.sh`

```diff
-PACKAGE_VERSION="0.1.0"
+PACKAGE_VERSION="$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["extra"]["chatom"]["release-version"];' "${ROOT}/composer.json")"
@@ build_artifacts
-  stage_package_archive "${ROOT}/packages/core" "axioma-studio-chatom"
-  … (10 строк)
+  stage_package_archive "${ROOT}/packages/core" "axiomasoft-chatom"
+  stage_package_archive "${ROOT}/packages/full" "axiomasoft-chatom-full"
+  stage_package_archive "${ROOT}/packages/delivery" "axiomasoft-chatom-delivery"
+  stage_package_archive "${ROOT}/packages/attachments" "axiomasoft-chatom-attachments"
+  stage_package_archive "${ROOT}/packages/presence" "axiomasoft-chatom-presence"
+  stage_package_archive "${ROOT}/packages/search" "axiomasoft-chatom-search"
+  stage_package_archive "${ROOT}/packages/forum" "axiomasoft-chatom-forum"
+  stage_package_archive "${ROOT}/packages/poll" "axiomasoft-chatom-poll"
+  stage_package_archive "${ROOT}/packages/voice" "axiomasoft-chatom-voice"
@@ profile_requirements / profile_providers — имена по таблице §P02.1-names; ветка `push)` удалена
@@ после создания приложения-потребителя, до `composer require`:
+  (cd "$app" && composer config minimum-stability RC && composer config prefer-stable true)
```
`tests/Consumer/matrix.json`: удалить строку(и) профиля `push`. Receipts: удалить `cell-*-push.json`,
`cell-php82-*`, `cell-php83-*` (строк нет в matrix после P01.4).

## §P02.1-claims — docs claim gate

`scripts/docs-claim-gate.php`: удалить функцию `chatomDocsCheckPackedConsistency()` (строки 527–563 на `18fdea8`)
и строку её вызова в `chatomDocsClaimGateRun()` (`grep -n chatomDocsCheckPackedConsistency`); в `$phpAllow`
`'Chatom\\Enums\\Webhooks\\WebhookEvent'` оставить (переименует P02.3 `strings`).
`tests/Consumers/Docs/claim-manifest.json`, для каждого claim с `artifact`:
```diff
-        "package": "axioma-studio/chatom",
-        "archive": "axioma-studio-chatom-0.5.0.zip",
-        "receipt": "tests/Consumers/P12/receipts/cell-php84-l13-sqlite-core.json"
+        "package": "axiomasoft/chatom",
+        "archive": "axiomasoft-chatom-1.0.0-rc.1.zip",
+        "receipt": "tests/Consumer/receipts/cell-php84-l13-sqlite-core.json"
```
(`batteries`, `forum` — аналогично: `cell-php84-l13-sqlite-batteries.json`, `…-forum.json`; archive —
`axiomasoft-chatom-full-1.0.0-rc.1.zip`, `axiomasoft-chatom-forum-1.0.0-rc.1.zip`). Поле `notes` «Composer name chatom/forum is current»
→ «Composer name axiomasoft/chatom-forum is current». Удалить из `docs/**` ссылки на `docs/upgrade/packed-extraction.md`.

CI `ci.yml`: удалить job `consumer-upgrade` целиком и шаг(и) с `test-consumer-upgrade.sh` в `consumer-install-postgres`.

---

## §P02.2-crosscheck

```bash
$PHP84 php -r '
$ours = array_map("str_getcsv", array_slice(file($argv[1], FILE_IGNORE_NEW_LINES), 1));
$p00 = array_map("str_getcsv", file($argv[2], FILE_IGNORE_NEW_LINES));
$h = array_flip(array_shift($p00));
$byOld = [];
foreach ($p00 as $r) { $byOld[$r[$h["old_fqcn"]]] = $r[$h["new_package"]]; }
$bad = 0;
foreach ($ours as [$item, $action, $old, $new, $pkg]) {
    if ($old === "" || $action === "delete") continue;
    $want = explode("|", $pkg)[0];
    $got = $byOld[$old] ?? "<missing>";
    if (! in_array($got, explode("|", $pkg), true)) { echo "MISMATCH $old ours=$pkg p00=$got\n"; $bad++; }
}
exit($bad ? 1 : 0);
' plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P02-design/move-map-p02.csv plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/P00/move-map-packages.csv
```
Ожидание: exit 0. (`new_package` в P00.5 — имена каталогов пакетов: `core`, `attachments`, `webhooks`, `broadcasting`, `presence`, `search`.)

## §P02.2-psr4

```bash
for p in attachments:Attachments presence:Presence search:Search; do d=${p%%:*}; n=${p##*:}
$PHP84 php -r '$f=$argv[1];$j=json_decode(file_get_contents($f),true);$a=$j["autoload"]["psr-4"];unset($a["Chatom\\"]);$j["autoload"]["psr-4"]=["Chatom\\".$argv[2]."\\"=>"src/"]+$a;file_put_contents($f,json_encode($j,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");' packages/$d/composer.json $n
done
```
(формат JSON сохраняется 4 пробелами; `git diff` — только строка PSR-4 и провайдер presence.)

## §P02.2-allowlist — временный allowlist L1

`tests/Arch/Support/ArchitectureGateScanner.php`:
```php
    /**
     * Core files that still name the attachments package until the attachment
     * seams move behind the legacy registration. The list may only shrink.
     *
     * @var list<string>
     */
    public const TEMPORARY_CORE_COMPANION_EDGES = [
        'packages/core/src/Capabilities/CapabilityCompiler.php',
        'packages/core/src/Console/Commands/MakePanelCommand.php',
        'packages/core/src/Http/Resources/AttachmentResource.php',
        'packages/core/src/Models/Messages/Message.php',
    ];
```
`companionImports()` пропускает файл, если относительный путь (от корня репо) ∈ списка **и** найденный префикс = `Chatom\Attachments\`.
Негативный контроль: существующий L1 mutation-тест остаётся красным на внедрённом `Chatom\Forum\` импорте.
`COMPANION_PREFIXES`: `'Chatom\\Presence\\Package\\'` → `'Chatom\\Presence\\'`.

`MakePanelCommandTest` (строки 55–73): кейсы → `[$base, $fqcn]` с полным FQCN базового класса:
`'CrmAttachment' => ['Attachment', 'Chatom\\Attachments\\Models\\Attachment']`, прочие — `'Chatom\\Models\\Channels\\Channel'` и т.д.;
ассерт `->toContain("use {$fqcn};")`.

---

## §P02.5-legacy — `packages/core/src/Plugins/LegacyRegistration.php` (полный код P02.5)

```php
<?php

declare(strict_types=1);

namespace Chatom\Plugins;

use Illuminate\Contracts\Foundation\Application;

/**
 * The only place a companion package may write into the core `chatom.*`
 * configuration or register a temporary core seam. Every method keeps the
 * "an explicit host setting wins" rule the providers used individually.
 *
 * @internal Temporary seam; replaced by the plugin registrar.
 */
final class LegacyRegistration
{
    /** Set a core driver default only while it is still the core fallback. */
    public static function defaultDriver(Application $app, string $type, string $name, string $coreFallback): void
    {
        if ($app['config']->get("chatom.drivers.{$type}") === $coreFallback) {
            $app['config']->set("chatom.drivers.{$type}", $name);
        }
    }

    /** @param array<string, mixed> $definition */
    public static function channelType(Application $app, string $key, array $definition): void
    {
        self::addKeyed($app, 'chatom.channel_types', $key, $definition);
    }

    /** @param array<string, mixed> $definition */
    public static function extension(Application $app, string $slug, array $definition): void
    {
        self::addKeyed($app, 'chatom.extensions', $slug, $definition);
    }

    /** @param class-string $provider */
    public static function panel(Application $app, string $provider): void
    {
        /** @var list<class-string> $panels */
        $panels = $app['config']->get('chatom.panels', []);

        if (! in_array($provider, $panels, true)) {
            $panels[] = $provider;
            $app['config']->set('chatom.panels', $panels);
        }
    }

    /** @param array<string, mixed> $definition */
    private static function addKeyed(Application $app, string $path, string $key, array $definition): void
    {
        /** @var array<string, array<string, mixed>> $items */
        $items = $app['config']->get($path, []);

        if (! array_key_exists($key, $items)) {
            $items[$key] = $definition;
            $app['config']->set($path, $items);
        }
    }
}
```
Before/after вызовов:
| Место | После |
|:--|:--|
| forum `registerChannelType()` | `LegacyRegistration::channelType($this->app, self::TYPE, self::definition());` |
| forum `registerPanel()` | `LegacyRegistration::panel($this->app, ForumPanelProvider::class);` |
| poll / voice `registerDefinition()` | `LegacyRegistration::extension($this->app, self::SLUG, self::definition());` |
| attachments `if (config('chatom.drivers.storage') === 'null')…` | `LegacyRegistration::defaultDriver($this->app, 'storage', 'flysystem', coreFallback: 'null');` |
| presence `…=== 'array'` | `LegacyRegistration::defaultDriver($this->app, 'presence', 'cache', coreFallback: 'array');` |
| search `…=== 'null'` | `LegacyRegistration::defaultDriver($this->app, 'search', 'database', coreFallback: 'null');` |
| attachments `config(['chatom-attachments.installed' => true]);` | остаётся до P02.4 (ключ своего пакета) |

Docblocks методов-обёрток в провайдерах сократить до одной строки «почему».

## §P02.5-keys — переименование config-ключей forum/voice

```bash
git mv packages/forum/config/forum.php packages/forum/config/chatom-forum.php
git mv packages/voice/config/voice.php packages/voice/config/chatom-voice.php
# mergeConfigFrom(__DIR__.'/../config/forum.php', 'forum') -> (…/chatom-forum.php, 'chatom-forum'); voice аналогично
git grep -lE "(config\(|->get\(|->set\(|Config::(get|set)\(|config\(\[)\s*['\"](forum|voice)\." -- packages tests docs \
  | xargs sed -i -E "s/(['\"])(forum|voice)\.([a-z_])/\1chatom-\2.\3/g"
```
После sed проверить `git diff` на ложные замены в строках, не являющихся config-ключами
(`'forum.` в именах маршрутов `chatom.forum.*` не затрагивается: у них префикс `chatom.`; `'voice.` —
только config). Контроль: `git grep -nE "config\(['\"](forum|voice)\." -- packages tests` → пусто.

## §P02.5-gate — `tests/Arch/LegacyRegistrationTest.php`

```php
<?php

declare(strict_types=1);

/**
 * Companion code writes chatom.* configuration only through LegacyRegistration.
 */
function foreignConfigWrites(string $root): array
{
    $hits = [];
    foreach (glob($root.'/packages/*/src', GLOB_ONLYDIR) ?: [] as $src) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() !== 'php' || str_ends_with($file->getPathname(), 'Plugins/LegacyRegistration.php')) {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            if (preg_match('/(->set\(|config\(\[|Config::set\()\s*[\'"]chatom\./', $code) === 1) {
                $hits[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }
    }
    sort($hits);

    return $hits;
}

test('only LegacyRegistration writes core chatom.* configuration', function (): void {
    expect(foreignConfigWrites(dirname(__DIR__, 2)))->toBe([]);
});

test('negative control: a direct chatom.* write is reported', function (): void {
    expect(foreignConfigWrites(__DIR__.'/fixtures/legacy-registration'))
        ->toBe(['packages/poll/src/Leaks.php']);
});
```
Фикстура `tests/Arch/fixtures/legacy-registration/packages/poll/src/Leaks.php`: `<?php $app['config']->set('chatom.extensions', []);`
(исключить путь из Pint/PHPStan, как `fixtures/gates`).

---

## §P02.3-manifests — новые пакеты

`packages/webhooks/composer.json`:
```json
{
    "name": "axiomasoft/chatom-webhooks",
    "description": "Webhook endpoints, signed delivery, SSRF-safe egress and redrive for chatom.",
    "type": "library",
    "license": "MIT",
    "require": {
        "php": "^8.4",
        "axiomasoft/chatom": "self.version",
        "illuminate/contracts": "^12.0|^13.0",
        "illuminate/support": "^12.0|^13.0"
    },
    "require-dev": "как у poll (P01.2 examples §7) + axiomasoft/chatom-testkit после P02.6",
    "autoload": { "psr-4": { "Chatom\\Webhooks\\": "src/" } },
    "autoload-dev": { "psr-4": { "Chatom\\Webhooks\\Tests\\": "tests/" } },
    "repositories": "как в §P02.1-manifests (карта versions + webhooks, broadcasting; без delivery)",
    "minimum-stability": "dev",
    "prefer-stable": true,
    "extra": {
        "laravel": { "providers": ["Chatom\\Webhooks\\WebhooksServiceProvider"] },
        "chatom": { "owns": {
            "namespaces": ["Chatom\\Webhooks\\"],
            "tables": ["chatom_webhook_deliveries", "chatom_webhook_endpoints"],
            "config": ["chatom-webhooks"],
            "publish-tags": ["chatom-webhooks-migrations"],
            "commands": ["chatom:relay", "chatom:redrive"]
        } }
    }
}
```
`broadcasting`: аналогично, имя `axiomasoft/chatom-broadcasting`, описание «Laravel Echo and Redis broadcast drivers and domain-event broadcasting for chatom.»,
PSR-4 `Chatom\Broadcasting\`, провайдер `Chatom\Broadcasting\BroadcastingServiceProvider`, `owns: {namespaces: ["Chatom\\Broadcasting\\"]}`.
`full.require`: `chatom`, `chatom-attachments`, `chatom-webhooks`, `chatom-broadcasting`, `chatom-presence` (`self.version`); описание — «engine, attachments, webhooks, broadcasting and presence».
core `owns.tables` += `chatom_outbox`. Удалить `delivery` из корня/versions (все manifests), `ArchitectureGateScanner::OWNED_TABLES`: `delivery` → `core` (`chatom_outbox`) + `webhooks` (2 таблицы).

`packages/webhooks/config/chatom-webhooks.php` — перенос секции `webhooks` из core config **дословно** (ключи/env) + :
```php
    'enabled' => env('CHATOM_WEBHOOKS_ENABLED', true),
    'table_names' => [
        'webhook_endpoints' => 'chatom_webhook_endpoints',
        'webhook_deliveries' => 'chatom_webhook_deliveries',
    ],
    'models' => [
        'webhook_endpoint' => Chatom\Webhooks\Models\WebhookEndpoint::class,
        'webhook_delivery' => Chatom\Webhooks\Models\WebhookDelivery::class,
    ],
```
Панельные таблицы: `Panel::table('webhook_endpoints')` читает `chatom.table_names` — поэтому webhooks-провайдер
в `register()` вызывает `LegacyRegistration::panelTables($app, ['webhook_endpoints' => …, 'webhook_deliveries' => …])` и
`LegacyRegistration::panelModels($app, [...])` (добавляют ключи в `chatom.table_names`/`chatom.models`, если их нет) — это сохраняет
per-panel префиксы без изменения `Panel`. Добавить эти два метода в `LegacyRegistration` (тот же шаблон `addKeyed`, значения — строки).
`WebhooksConfig` (статические геттеры) — копия `Config::webhook*()` с ключами `chatom-webhooks.*` и теми же дефолтами.

## §P02.3-outbox — core Outbox (ядро алгоритма)

```php
namespace Chatom\Outbox\Contracts;

use Chatom\Outbox\OutboxRecord;
use Chatom\Panels\Panel;

/**
 * A durable consumer of staged domain events. Runs inside the staging
 * transaction (or the relay's claim transaction) on the panel connection.
 */
interface OutboxConsumer
{
    /** Stable key, e.g. "webhooks". */
    public function key(): string;

    /**
     * Record this consumer's durable work for the event. Must be idempotent per
     * event id. Return true when work was recorded (the intent becomes "fanned").
     * Register after-commit side effects on $panel's connection, never send here.
     */
    public function consume(Panel $panel, OutboxRecord $record): bool;
}
```
```php
namespace Chatom\Outbox;

/** Immutable view of one outbox row handed to consumers. */
final readonly class OutboxRecord
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public string $eventId,
        public string $event,
        public array $payload,
        public ?string $topic,
    ) {}
}

final readonly class OutboxStageResult
{
    /** @param list<string> $consumers keys that recorded work */
    public function __construct(
        public string $eventId,
        public string $status,      // open|fanned|settled (existing statuses; 'dispatched' legacy read-only)
        public bool $replayed,
        public array $consumers,
    ) {}
}
```
```php
namespace Chatom\Outbox;

final class OutboxWriter implements Contracts\OutboundEventSink
{
    public function __construct(private readonly PanelRegistry $panels) {}

    public function dispatch(OutboxEvent $event, array $payload, ?string $panel = null): void
    {
        $eventId = is_string($payload['event_id'] ?? null) && $payload['event_id'] !== ''
            ? $payload['event_id'] : (string) Str::uuid7();
        $topic = isset($payload['channel_id']) ? (string) $payload['channel_id'] : null;
        $this->stage($this->panels->get($panel ?? 'default'), $event->value, $eventId, $payload, $topic);
    }

    /** @param array<string, mixed> $payload */
    public function stage(Panel $panel, string $event, string $eventId, array $payload, ?string $topic): OutboxStageResult
    {
        $connection = PanelTransaction::connection($panel);
        $run = fn (): OutboxStageResult => $this->expand($panel, $event, $eventId, $payload, $topic);

        // Same rule as before the split: own the transaction only when the caller has none.
        return $connection->transactionLevel() === 0 ? $connection->transaction($run) : $run();
    }

    /** Complete one row the relay already locked. */
    public function completeLocked(Panel $panel, array $row): OutboxStageResult { /* decode row → expand(...) */ }

    private function expand(Panel $panel, string $event, string $eventId, array $payload, ?string $topic): OutboxStageResult
    {
        // 1. existing = select by event_id; status in [fanned, settled, dispatched] → replayed result, no consumers.
        // 2. existing === null → insert row status 'open' (columns exactly as EventIntentFanout::expand:
        //    id uuid7, event_id, panel, topic, event, payload json, available_at now, status open, attempts 0, timestamps);
        //    UniqueConstraintViolationException → recurse (another writer won the race).
        // 3. $record = new OutboxRecord(...); $worked = [];
        //    foreach (LegacyRegistration::outboxConsumers($app) as $consumer) if ($consumer->consume($panel, $record)) $worked[] = $consumer->key();
        // 4. update row: status = $worked === [] ? 'settled' : 'fanned', dispatched_at = now, updated_at = now.
        // 5. return new OutboxStageResult($eventId, $status, false, $worked).
    }
}
```
`OutboxRelay::processPanel()` — прежний claim-цикл (`whereIn status [pending, open]`, `available_at <= now`, `FOR UPDATE SKIP LOCKED` на pgsql,
иначе `lockForUpdate`) с `completeLocked()` вместо фан-аута; диспатч джобов — ответственность консюмера (afterCommit).
`LegacyRegistration`:
```php
    /** @param class-string<\Chatom\Outbox\Contracts\OutboxConsumer> $consumer */
    public static function outboxConsumer(Application $app, string $consumer): void
    { $app->tag([$consumer], 'chatom.legacy.outbox-consumers'); }

    /** @return iterable<\Chatom\Outbox\Contracts\OutboxConsumer> */
    public static function outboxConsumers(Application $app): iterable
    { return $app->tagged('chatom.legacy.outbox-consumers'); }
```
(аналогично: `purgeParticipant`/`purgeParticipants` — тег `chatom.legacy.purge`, `pruner` — `chatom.legacy.pruners`,
`doctorSlice` — `chatom.legacy.doctor-slices`, `panelSchema` — `chatom.legacy.panel-schema`, `messageContribution` — `chatom.legacy.message-contributions`,
`capabilityEvaluator(Capability, class)` — массив в static-реестре приложения через `$app->instance('chatom.legacy.capabilities', …)`,
`telemetryLabelValues(string $key, list<string> $values)` — `$app->instance`-карта, читаемая `LabelGuard` через контейнер.)

`WebhookFanout implements OutboxConsumer` (webhooks): `key(): 'webhooks'`; `consume()`:
если `! WebhooksConfig::enabled()` → `false`; иначе тело `EventIntentFanout::eligibleEndpoints` + `insertDelivery` (дословно, таблицы через
`$panel->table('webhook_…')`), затем `$connection->afterCommit(fn () => Bus::dispatch(new DeliverWebhook(...)))` для каждой созданной delivery;
возвращает `$eligible !== []`. `FanoutOutcome` строится `WebhookDispatcher::dispatch()` из `OutboxStageResult` + подсчёта deliveries (для тестов/API прежняя форма).

Новый core-тест (`packages/core` после P02.6; до этого `tests/Feature/OutboxWriterTest.php`):
```php
it('stages a settled outbox row when no consumer is registered', function (): void {
    // core-only app (без WebhooksServiceProvider): отправить сообщение → строка outbox с event 'message.created', status 'settled'
});
it('marks the intent fanned when a consumer records work', function (): void { /* fake consumer returns true */ });
it('does not call consumers again for a replayed event id', function (): void { /* второй stage с тем же event_id → replayed, consumer вызван 1 раз */ });
```

## §P02.3-seams — швы core (before → after)

| Файл | Before | After |
|:--|:--|:--|
| `ChatomServiceProvider.php:144` | `bind(OutboundEventSink::class, NullOutboundEventSink::class)` | `bind(OutboundEventSink::class, OutboxWriter::class)` |
| `PanelTablesBuilder::createAll` :80 | `$this->createDeliveryLedger(panel: $panel);` | `$this->createOutbox(panel: $panel); foreach (LegacyRegistration::panelSchemas(app()) as $c) { $c->create($panel); }` |
| `createDeliveryLedger` :462–537 | outbox + 2 webhook-таблицы | `createOutbox()` (только outbox-блок, дословно); webhook-блоки → `Webhooks\Schema\WebhookTables::create(Panel)` (дословно) |
| `dropAll` :90–92 | dropIfExists deliveries, endpoints, outbox | контрибьюторы `drop($panel)` (в обратном порядке) затем outbox |
| `expectedTables` :543 | включает webhook-таблицы | core-список без них + `array_merge` `expectedTables($panel)` контрибьюторов |
| `operationalIndexes` :580 | outbox + (companion) | core + контрибьюторы |
| `MessageService::deliveryBlocksPurge` :303 | запрос к `webhook_deliveries` | `foreach (LegacyRegistration::purgeParticipants(app()) as $p) { if ($p->blocksPurge($panel, $messageId)) return true; } return false;` |
| `PruneCommand` | `pruneDeliveries` + вывод «… and {$deliveries} webhook delivery(ies)» | outbox prune (без изменений запроса, F-P02-01) + `foreach pruners: $this->components->info($pruner->prune($panels, $cutoff))`; первая строка: «Pruned {$outbox} outbox row(s). Kept {$protected} operation receipt(s).» |
| `DoctorReportBuilder::backlogSlice` + lease-check :370 | webhook-таблицы/ключи | слайс `DOC-BACKLOG` строится контрибьюторами `doctorSlices()` (webhooks даёт прежние коды `DOC-BACKLOG-*` и lease-check дословно); без контрибьютора core отдаёт прежнюю находку `DOC-BACKLOG-010` с текстом «Delivery tables are absent; backlog counts are skipped.» и remediation «Install the webhooks companion when webhook fan-out is required.» |
| `LabelGuard.php:58` | `SuppressionReason::tryFrom($raw)?->value` | `in_array($raw, LegacyRegistration::telemetryLabelValues(app(), 'failure_class'), true) ? $raw : null` (webhooks регистрирует `array_column(SuppressionReason::cases(), 'value')`) |
| `ConfigurationCompiler` :51, :84 | секция `webhooks`; model keys webhook | удалить `'webhooks'` из списка секций; из массива model keys — `webhook_endpoint`, `webhook_delivery` (outbox остаётся) |
| `Support\Config::webhook*()` | 10 геттеров | удалить; вызовы → `Chatom\Webhooks\WebhooksConfig::*` |
| `config/chatom.php` | секция `webhooks`, `table_names.webhook_*`, `models.webhook_*` | удалить (перенесены) |

Интерфейсы (`Chatom\Plugins\Legacy\`):
```php
interface MessagePurgeParticipant {
    /** True when durable in-flight work still references the message. */
    public function blocksPurge(Panel $panel, string $messageId): bool;
    /** Remove owned data for a purged message; throw MessageRejectedException to abort the purge. */
    public function purge(Panel $panel, Message $message): void;
}
interface Pruner { public function prune(PanelRegistry $panels, CarbonInterface $cutoff): string; } // returns one summary line
interface DoctorSliceContributor {
    /** @return array{0: list<DoctorFinding>, 1: array<string, mixed>} */
    public function slice(Panel $panel): array;
    public function sliceCode(): string; // e.g. 'DOC-BACKLOG'
}
interface PanelSchemaContributor {
    public function create(Panel $panel): void;   // idempotent (hasTable guards), same DDL as before
    public function drop(Panel $panel): void;
    /** @return list<string> */ public function expectedTables(Panel $panel): array;
    /** @return list<array{table: string, columns: list<string>, query: string, name?: string}> */
    public function operationalIndexes(Panel $panel): array;
    public function createsEntity(string $entity): bool; // createTable()/dropTable() delegation
    public function createEntity(Panel $panel, string $entity): void;
    public function dropEntity(Panel $panel, string $entity): void;
}
```
Webhooks: `WebhookPurgeGuard` (`blocksPurge` = тело `deliveryBlocksPurge`, `purge` — no-op), `WebhookDeliveryPruner`
(тело `pruneDeliveries` + `WebhooksConfig::retentionDays()`; строка «Pruned {$n} webhook delivery(ies).»), `WebhookBacklogDoctorSlice`,
`WebhookPanelSchema` (`createsEntity` → false; create/drop/expected/indexes — webhook-части).

`WebhooksServiceProvider`:
```php
public function register(): void
{
    $this->mergeConfigFrom(__DIR__.'/../config/chatom-webhooks.php', 'chatom-webhooks');
    LegacyRegistration::panelTables($this->app, (array) config('chatom-webhooks.table_names'));
    LegacyRegistration::panelModels($this->app, (array) config('chatom-webhooks.models'));
    LegacyRegistration::outboxConsumer($this->app, WebhookFanout::class);
    LegacyRegistration::purgeParticipant($this->app, WebhookPurgeGuard::class);
    LegacyRegistration::pruner($this->app, WebhookDeliveryPruner::class);
    LegacyRegistration::doctorSlice($this->app, WebhookBacklogDoctorSlice::class);
    LegacyRegistration::panelSchema($this->app, WebhookPanelSchema::class);
    LegacyRegistration::telemetryLabelValues($this->app, 'failure_class', array_column(SuppressionReason::cases(), 'value'));
    $this->app->bind(DnsResolver::class, SystemDnsResolver::class);
}

public function boot(): void
{
    $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    if ($this->app->runningInConsole()) {
        $this->commands([RelayCommand::class, RedriveCommand::class]);
        $this->publishes([__DIR__.'/../database/migrations' => $this->app->databasePath('migrations')], 'chatom-webhooks-migrations');
    }
}
```
`BroadcastingServiceProvider`: `register()` — `ChatManager` `extend('broadcast','echo'|'redis')` (дословно из `DeliveryServiceProvider`); `boot()` — `Event::subscribe(BroadcastDomainEvents::class)`.
Core publish-tag outbox-миграции — `chatom-migrations` (outbox-миграция теперь в `packages/core/database/migrations`).

---

## §P02.4-seams — core-интерфейсы attachments-швов

```php
namespace Chatom\Plugins\Legacy;

/** @internal Temporary seam; replaced by the plugin registrar. */
interface MessageContribution
{
    public function key(): string; // 'attachments'
    /** @return array<string, mixed> Laravel rules merged into SendMessageRequest::rules() */
    public function sendRules(): array;
    /** Keys that alone make a send content-bearing (required_without_all partners of content/body). */
    public function contentKey(): string; // 'attachments'
    /** @return list<object> DTOs stored in SendMessageData::$contributions[key()] */
    public function fromValidated(array $validated): array;
    /** @return list<string> relations to eager-load for history/edit when the capability allows */
    public function eagerLoads(Panel $panel): array;
    /** @return array<string, mixed> fields added to MessageResource::toArray() */
    public function resourceFields(Message $message, Request $request): array;
}

interface CapabilityEvaluator
{
    /** @param array<string, mixed> $config compiled chatom config */
    public function state(Panel $panel, array $config): CapabilityState;
}

interface ProvidesErrorCode
{
    public function errorCode(): ErrorCode;
}
```
`LegacyRegistration` += `messageContribution()/messageContributions()`, `capabilityEvaluator(Capability $c, string $class)/capabilityEvaluatorFor(Capability $c)`,
`insertSendPipe(Application $app, string $pipe, string $after)` (вставляет FQCN в `chatom.pipeline.send_message` сразу после `$after`; если `$pipe` уже есть — no-op;
если `$after` отсутствует — `InvalidPipelineException`), `provideFeature(Application $app, string $feature)` / `featureProvided(string)` (замена `chatom-attachments.installed`).

## §P02.4-core-sites — core before → after (19 файлов)

| Файл | After |
|:--|:--|
| `Data/Messages/SendMessageData.php` | `$attachments` → `public array $contributions = []` (`array<string, list<object>>`); `with()` переносит; helper `hasContributions(): bool` (любой непустой список) |
| `Http/Requests/SendMessageRequest.php` | правила `attachments.*` и `attachmentPayloads()` удалить; `rules()` = core-правила + `array_merge` `sendRules()` контрибьюций; `required_without_all:body,attachments` → `required_without_all:` + `body` + ключи `contentKey()` (строится динамически); метод `contributionPayloads(): array<string, list<object>>` |
| `Http/Controllers/MessageController.php` | `attachments: array_map(...)` → `contributions: $request->contributionPayloads()`; guard: если `$request->filled('attachments')` и нет контрибьюции `attachments` → `throw new MessageRejectedException(reason: 'attachments_disabled')` (**residue**, PLAN3.P08.3); `loadMissing('attachments')` → `loadMissing(LegacyRegistration::messageEagerLoads(app(), $panel))` |
| `Http/Resources/MessageResource.php` | строка `'attachments' => …` → `...$this->contributedFields($request)` на том же месте в массиве (порядок ключей wire сохраняется: вставка сразу после `content`) |
| `Repositories/Messages/EloquentMessageRepository.php:205` | `if (allowsRead(Capability::Attachments)) with('attachments')` → `foreach contributions: if capability of contribution allowsRead → with($contribution->eagerLoads($panel))` (для attachments capability — `Capability::Attachments`, residue) |
| `Pipeline/Pipes/ValidateContent.php:63` | `$data->attachments === []` → `! $data->hasContributions()` |
| `Services/Messages/MessageService.php` | `deleteAttachmentBlobs()` + импорт `MediaState` → `foreach purgeParticipants: $p->purge($panel, $message)` (attachments-участник = тело метода дословно, включая `attachment_purge_blocked`/`attachment_delete_failed`) |
| `Capabilities/CapabilityCompiler.php` | `self::attachments(...)` → `self::evaluated(Capability::Attachments, $panel, $config)`: evaluator зарегистрирован → его state; иначе `featureEnabled($cap->value) ? Absent : Disabled`; импорт модели удалить |
| `Support/ErrorRegistry.php:78–79` | в начале `match`: `$exception instanceof ProvidesErrorCode => $exception->errorCode(),`; две attachment-строки удалить |
| `Configuration/ConfigurationCompiler.php` | `'attachments'` из списка секций удалить; model key `attachment` из списка «может отсутствовать» удалить; параметр `attachmentsInstalled` → `providedFeatures: list<string>`; строка :232 → `if (! in_array('attachments', $providedFeatures, true) && …)` (**residue**) |
| `ChatomServiceProvider.php` | `attachmentsInstalled: config('chatom-attachments.installed')…` → `providedFeatures: LegacyRegistration::providedFeatures($this->app)`; биндинги `AttachmentStoreRepository`/`AttachmentProbe` удалить |
| `Console/Commands/MakePanelCommand.php` | `ENTITIES['attachments']` и импорт модели удалить; дополнительные сущности = `LegacyRegistration::panelEntities(app())` (attachments регистрирует `['attachments' => ['Attachment', Attachment::class]]` методом `panelEntity($app, 'attachments', 'Attachment', Attachment::class)`); сгенерированный файл идентичен прежнему (тест `MakePanelCommandTest`) |
| `Schema/PanelTablesBuilder.php` | `defineAttachments` + ветки `attachments` в `createAll`/`createTable`/`expectedTables` → `AttachmentPanelSchema` (контрибьютор); `createTable($panel, $entity)`: сначала контрибьюторы `createsEntity($entity)` |
| `Support/Config.php:96` | `attachmentsDisk()` удалить → `Chatom\Attachments\AttachmentsConfig::disk()` (`chatom-attachments.disk`) |
| `Support/ExtensionPresets.php` | пресет `chatom.image` + `ImageData` → attachments (`LegacyRegistration::extension($app, 'chatom.image', ImagePreset::definition())`) |
| `Models/Messages/Message.php` | метод `attachments()` удалить; attachments-провайдер: `Message::resolveRelationUsing('attachments', fn (Message $m) => $m->hasMany($m->chatomRelatedModel('attachment'), 'message_id'))` (FK-колонка — как в удалённом методе) |
| `config/chatom.php` | секция `attachments`, `table_names.attachments`, `models.attachment`, пайпы `ValidateAttachments`/`PersistAttachments` в `pipeline.send_message` → удалить (attachments вставляет пайпы: `insertSendPipe(ValidateAttachments::class, after: AuthorizeSender::class)`, `insertSendPipe(PersistAttachments::class, after: PersistMentions::class)`) |
| комментарии: `Content/ChatomDocument.php:20,107`, `Contracts/Extensions/ExtensionPayload.php:13`, `Data/Extensions/{LinkCardData,ResolvedExtension}.php`, `Enums/Messages/MessageType.php:10–11`, `Models/Concerns/HasChatomPanel.php`, `Operations/MessageSendFingerprint.php:14–16`, `Panels/Panel.php:376`, `Pipeline/Pipes/ValidateContent.php:29`, `Http/Resources/ExtensionResource.php`, `Drivers/Storage/NullStorageDriver.php`, `Contracts/Drivers/StorageDriver.php`, `Exceptions/Drivers/StorageDriverUnavailableException.php` | переписать без слова «attachment» (смысл сохранить: «hand-rolled readonly DTO», «storage payloads» и т.п.) |

Регрессионный тест порядка пайпов (attachments tests):
```php
it('keeps the send pipeline order when attachments are installed', function (): void {
    expect(config('chatom.pipeline.send_message'))->toBe([
        ValidateContent::class, NormalizeContent::class, ParseMentions::class, AuthorizeSender::class,
        ValidateAttachments::class, ApplyContentFilters::class, EnforceRateLimit::class, PersistMessage::class,
        PersistMentions::class, PersistAttachments::class, AttachExtensions::class, BroadcastMessage::class,
        RecordOutboxEvent::class, NotifyOfflineMembers::class,
    ]);
});
```

## §P02.4-residue — допустимые упоминания в core после P02.4 (`git grep -niE "attachment" packages/core/src`)

| Файл | Шаблон строки | Владелец удаления |
|:--|:--|:--|
| `Enums/Errors/ErrorCode.php` | `case AttachmentTooLarge = 'attachment_too_large';`, `case AttachmentsDisabled = 'attachments_disabled';` | P04.3 |
| `Capabilities/Capability.php` | `case Attachments = 'attachments';` | PLAN3.P08.1 |
| `Diagnostics/ConfigurationDiagnostics.php` | `Capability::Attachments->value =>` ×3, `Capability::Attachments->value,` ×1, remediation-строка `chatom.models.attachment` | PLAN3.P08.1 |
| `Panels/Panel.php` | `'attachments'` в списке фич по умолчанию | PLAN3.P08.1 |
| `Support/ChannelTypeDefinition.php` | `public bool $attachments`, `attachments:` (×3 строки) | PLAN3.P08.1 |
| `Support/ChannelTypePresets.php` | `attachments: true,` ×3 | PLAN3.P08.1 |
| `Support/ExtensionTypeDefinition.php` | `STORAGE_ATTACHMENT = 'attachment'` + docblock-строки о kind | PLAN3.P08.2 |
| `Http/Controllers/MessageController.php` | guard `'attachments'` / `attachments_disabled` | PLAN3.P08.3 |
| `Configuration/ConfigurationCompiler.php` | `'attachments'` (providedFeatures default) | PLAN3.P08.1 |
| `Repositories/Messages/EloquentMessageRepository.php` | `Capability::Attachments` | PLAN3.P08.3 |
Любая иная строка — дефект шва. Для webhooks: `git grep -niE "webhook" packages/core/src` → только `Events/EventFamily.php` (`$webhook`, `'webhook' =>`),
`Events/EventFamilyRegistry.php` (флаг `webhook: true` в определениях и связанные строки), `Events/EventEnvelope.php:59` (`$family->webhook`) — владелец PLAN3.P10.1.
Формат `tests/Arch/core-companion-residue.json` (P02.8): `{"schema":"chatom-core-residue/v1","entries":[{"path":"…","pattern":"<regex>","max":N,"owner":"P04.3"}]}`.

---

## §P02.6-testkit

`packages/testkit/composer.json`: имя `axiomasoft/chatom-testkit`, `type: library`, require `php ^8.4`, `axiomasoft/chatom: self.version`,
`orchestra/testbench: ^10.12|^11.3`, `pestphp/pest: ^5.0`; PSR-4 `Chatom\Testkit\` → `src/`; `autoload.files: ["src/functions.php"]`.
Корень и каждый пакет: `require-dev` += `"axiomasoft/chatom-testkit": "self.version"`; versions-карта += testkit.

```php
namespace Chatom\Testkit;

abstract class PackageTestCase extends \Orchestra\Testbench\TestCase
{
    /** @return list<class-string> */
    abstract protected function chatomProviders(): array;

    protected function getPackageProviders($app): array { return $this->chatomProviders(); }

    protected function defineEnvironment($app): void
    {
        // Тело корневого tests/TestCase::defineEnvironment без строки FakeAttachmentProbe:
        // app.key, database.default=testing, connection из Database\TestDatabaseGuard::connectionConfigFromEnvironment(),
        // assertSafeForDestructiveWork для pgsql, forum_testing ветка (CHATOM_TEST_FORUM_CONNECTION) → только в forum TestCase.
    }
}
```
`src/functions.php`: `namespace Chatom\Testkit; function fakeId(string $label): string { … }` (тело из `tests/Pest.php`);
в `Pest.php` пакетов: `use function Chatom\Testkit\fakeId;` не нужен для глобальных вызовов — объявить также глобальную обёртку
`if (! function_exists('fakeId')) { function fakeId(string $label): string { return \Chatom\Testkit\fakeId($label); } }` в том же файле (вне namespace — второй файл `src/global.php` в `autoload.files`).

## §P02.6-helpers — перенос helpers

| Было (`tests/…`) | Стало |
|:--|:--|
| `Support/Database/{TestDatabaseGuard,UnsafeTestDatabaseException,TestDatabaseIdentity,IsolatedPanelDatabase}.php` (`Chatom\Tests\Support\Database`) | `packages/testkit/src/Database/*` (`Chatom\Testkit\Database`) |
| `Support/Concurrency/**` (+`bin/*.php`) | `packages/testkit/src/Concurrency/**`, `packages/testkit/bin/*.php` |
| `Support/ContractSchema.php`, `Support/RecoveryFixtures.php`, `Support/StagedAttachment.php` | `packages/testkit/src/{ContractSchema,RecoveryFixtures,StagedAttachment}.php` |
| `Fixtures/Extensions/Counter*.php` | `packages/testkit/src/Fixtures/Extensions/*` |
| `Support/Performance/QueryProbe.php` | `packages/testkit/src/Performance/QueryProbe.php` (остальные Performance — root) |
| `Support/Forum/RenamesForumPanel.php` | `packages/forum/tests/Support/RenamesForumPanel.php` (`Chatom\Forum\Tests\Support`) |
| `Support/SendMessageJob.php` | `packages/core/tests/Support/SendMessageJob.php` (`Chatom\Core\Tests\Support`) |
Замена namespace-ссылок: `git grep -l 'Chatom\\Tests\\Support\\Database' | xargs sed -i 's/Chatom\\\\Tests\\\\Support\\\\Database/Chatom\\\\Testkit\\\\Database/g'` — и по строке на каждую строку таблицы (одинарный и двойной backslash).
`bin/actor.php` ищется через `ProcessWorker` — путь от `__DIR__` пересчитать (`dirname(__DIR__, 2).'/bin/…'`).

## §P02.6-move — цикл переноса тестов

```bash
tail -n +2 var/p02/facts/test-owner.tsv | while IFS=$'\t' read -r path owner _ _ rel; do
  case "$owner" in
    root) continue ;;
    root-integration) dest="tests/Integration/${rel#*/}" ;;   # strip Unit/ or Feature/
    *) sub="${rel}"; sub="${sub/Feature\/Forum\//Feature/}"; sub="${sub/Unit\/Forum\//Unit/}"
       sub="${sub/Feature\/Poll\//Feature/}"; sub="${sub/Feature\/Voice\//Feature/}"; sub="${sub/Unit\/Voice\//Unit/}"
       dest="packages/${owner}/tests/${sub}" ;;
  esac
  mkdir -p "$(dirname "$dest")" && git mv "$path" "$dest"
done
```
Корневой `phpunit.xml`: удалить suites `Unit`, `Feature` (пустые), добавить `<testsuite name="Integration"><directory>tests/Integration</directory></testsuite>`;
`tests/Pest.php`: `uses(TestCase::class)->in('Integration', 'Regression', 'Performance');`.

---

## §P02.7-moves

| Было | Стало |
|:--|:--|
| `clients/client/src/**` | `packages/core/js/core/**` |
| `clients/vue/src/**`, `clients/vue/env.d.ts` | `packages/core/js/vue/**`, `packages/core/js/vue/env.d.ts` |
| `clients/react/src/**` | `packages/core/js/react/**` |
| `clients/widget/src/**`, `clients/widget/env.d.ts` | `packages/core/js/widget/**` |
| `clients/widget/demo/**` | `packages/core/js/widget-demo/**` |
| `clients/forum/src/{index.ts,types.ts,client…}` (всё вне `src/vue`) | `packages/forum/js/core/**` |
| `clients/forum/src/vue/**` | `packages/forum/js/vue/**` |
| `clients/poll/src/**` | `packages/poll/js/vue/**` |
| `clients/voice/src/**` | `packages/voice/js/vue/**` |
| `clients/playground/**` | `apps/playground/**` |
Конфиги `clients/*/{package.json,tsconfig*.json,tsup.config.ts,vite*.config.ts,vitest.config.ts}` не переносятся — заменяются новыми (ниже), старые `git rm`.
Импорты внутри forum из `./vue/...` ↔ `../...` пересчитать (`js/vue` → `../core/...` если vue-часть импортировала корневые модули относительным путём: `grep -rn "from \"\.\./" packages/forum/js/vue`).

## §P02.7-imports — `artifacts/P02-design/scripts/rewrite-js-imports.mjs` (файл лежит в артефактах)

```js
// node rewrite-js-imports.mjs <file…>  — rewrites npm specifiers in-place (.ts .tsx .vue .md .mjs .stub .json)
import { readFileSync, writeFileSync } from "node:fs";
const map = [
  ["@chatom/forum/vue", "@axiomasoft/chatom-forum/vue"],
  ["@chatom/vue/style.css", "@axiomasoft/chatom/vue/style.css"],
  ["@chatom/vue/theme.css", "@axiomasoft/chatom/vue/theme.css"],
  ["@chatom/vue/theme/", "@axiomasoft/chatom/vue/theme/"],
  ["@chatom/poll/style.css", "@axiomasoft/chatom-poll/vue/style.css"],
  ["@chatom/voice/style.css", "@axiomasoft/chatom-voice/vue/style.css"],
  ["@chatom/forum", "@axiomasoft/chatom-forum"],
  ["@chatom/client", "@axiomasoft/chatom"],
  ["@chatom/react", "@axiomasoft/chatom/react"],
  ["@chatom/widget", "@axiomasoft/chatom/widget"],
  ["@chatom/vue", "@axiomasoft/chatom/vue"],
  ["@chatom/poll", "@axiomasoft/chatom-poll/vue"],
  ["@chatom/voice", "@axiomasoft/chatom-voice/vue"],
];
for (const file of process.argv.slice(2)) {
  let src = readFileSync(file, "utf8"); const before = src;
  for (const [from, to] of map) src = src.split(from).join(to); // longest-first order above
  if (src !== before) { writeFileSync(file, src); console.log("rewrote", file); }
}
```
Запуск: `git ls-files packages/*/js apps examples docs 'packages/core/stubs/**' README.md ROADMAP.md scripts tests/Consumers | grep -E '\.(ts|tsx|vue|md|mjs|stub|json|sh|php)$' | xargs node …`.
Контроль: `git grep -n "@chatom/" -- ':!plans' ':!audits' ':!planning' ':!CHANGELOG.md' ':!docs/package-lock.json'` → пусто.

## §P02.7-core-package — `packages/core/package.json`

```json
{
  "name": "@axiomasoft/chatom",
  "version": "1.0.0-rc.1",
  "description": "chatom TypeScript SDK: headless client, Vue and React UI kits, embeddable widget.",
  "license": "MIT",
  "type": "module",
  "sideEffects": ["**/*.css", "./dist/widget/*"],
  "files": ["dist"],
  "exports": {
    ".": { "types": "./dist/core/index.d.ts", "import": "./dist/core/index.js" },
    "./vue": { "types": "./dist/vue/index.d.ts", "import": "./dist/vue/index.js" },
    "./vue/style.css": "./dist/vue/style.css",
    "./vue/theme.css": "./dist/vue/theme.css",
    "./vue/theme/*.css": "./dist/vue/theme/*.css",
    "./react": { "types": "./dist/react/index.d.ts", "import": "./dist/react/index.js" },
    "./widget": { "types": "./dist/widget/index.d.ts", "import": "./dist/widget/chatom-widget.mjs" },
    "./widget/chatom-widget.js": "./dist/widget/chatom-widget.js",
    "./package.json": "./package.json"
  },
  "scripts": {
    "build": "pnpm run build:core && pnpm run build:vue && pnpm run build:react && pnpm run build:widget && pnpm run build:types",
    "build:core": "vite build -c js/core/vite.config.ts",
    "build:vue": "vite build -c js/vue/vite.config.ts",
    "build:react": "vite build -c js/react/vite.config.ts",
    "build:widget": "vite build -c js/widget/vite.config.ts",
    "build:types": "vue-tsc -p js/tsconfig.build.json && tsc -p js/react/tsconfig.build.json",
    "typecheck": "vue-tsc -p js/tsconfig.json --noEmit && tsc -p js/react/tsconfig.json --noEmit",
    "test": "vitest run -c js/core/vitest.config.ts && vitest run -c js/vue/vitest.config.ts && vitest run -c js/react/vitest.config.ts && vitest run -c js/widget/vitest.config.ts",
    "demo": "vite -c js/widget-demo/vite.config.ts",
    "lint:package": "publint && attw --pack . --profile esm-only"
  },
  "engines": { "node": ">=22" },
  "peerDependencies": {
    "laravel-echo": "^1.16.0 || ^2.0.0",
    "vue": "^3.3.0",
    "react": "^18.0.0 || ^19.0.0",
    "react-dom": "^18.0.0 || ^19.0.0"
  },
  "peerDependenciesMeta": {
    "laravel-echo": { "optional": true },
    "vue": { "optional": true },
    "react": { "optional": true },
    "react-dom": { "optional": true }
  },
  "devDependencies": {
    "@arethetypeswrong/cli": "^0.18.5",
    "@testing-library/dom": "^10.4.0",
    "@testing-library/react": "^16.1.0",
    "@types/node": "^22.20.4",
    "@types/react": "^19.0.0",
    "@types/react-dom": "^19.0.0",
    "@vitejs/plugin-vue": "^5.2.0",
    "@vue/test-utils": "^2.4.0",
    "happy-dom": "^15.11.0",
    "publint": "^0.3.24",
    "react": "^19.0.0",
    "react-dom": "^19.0.0",
    "typescript": "^5.7.2",
    "vite": "^5.4.0",
    "vitest": "^2.1.8",
    "vue": "^3.5.0",
    "vue-tsc": "^2.2.0"
  }
}
```
`vue` у widget был `dependency` — теперь dev (widget-бандл инлайнит Vue; ESM-вход `./widget` тоже самодостаточен).

`packages/core/js/tsconfig.json` (общий; строгий набор дословно из `clients/vue/tsconfig.json`) +:
```json
{
  "compilerOptions": {
    "jsx": "preserve",
    "baseUrl": ".",
    "paths": {
      "@axiomasoft/chatom": ["./core/index.ts"],
      "@axiomasoft/chatom/vue": ["./vue/index.ts"]
    }
  },
  "include": ["core", "vue", "widget", "vue/env.d.ts", "widget/env.d.ts"],
  "exclude": ["**/dist", "react"]
}
```
`js/tsconfig.build.json`: extends `./tsconfig.json`, `noEmit false`, `emitDeclarationOnly true`, `declaration`, `declarationMap`, `outDir "../dist"`, `rootDir "."`,
exclude `**/__tests__/**`, `**/*.test.ts`, `widget-demo`. `js/react/tsconfig.json`: строгий набор из `clients/react/tsconfig.json`, `jsx: react-jsx`,
тот же `paths` (`"@axiomasoft/chatom": ["../core/index.ts"]`), include `["."]`; `tsconfig.build.json` → `outDir "../../dist/react"`, `rootDir "."`.

`js/vue/vite.config.ts` — копия `clients/vue/vite.config.ts` c изменениями:
```diff
-const distUrl = new URL("dist/", import.meta.url);
-const themeSrcUrl = new URL("src/theme/", import.meta.url);
+const distUrl = new URL("../../dist/vue/", import.meta.url);
+const themeSrcUrl = new URL("./theme/", import.meta.url);
@@
-      entry: fileURLToPath(new URL("src/index.ts", import.meta.url)),
+      entry: fileURLToPath(new URL("./index.ts", import.meta.url)),
@@ build
+    outDir: fileURLToPath(distUrl),
+    emptyOutDir: true,
@@ rollupOptions
-      external: ["vue", "@chatom/client"],
+      external: [/^vue(\/.*)?$/, /^@axiomasoft\/chatom(\/.*)?$/],
```
`js/core/vite.config.ts`:
```ts
import { fileURLToPath } from "node:url";
import { defineConfig } from "vite";

// Headless client: ESM only, peers stay external so the consumer owns one copy.
export default defineConfig({
  build: {
    lib: { entry: fileURLToPath(new URL("./index.ts", import.meta.url)), formats: ["es"], fileName: () => "index.js" },
    outDir: fileURLToPath(new URL("../../dist/core/", import.meta.url)),
    emptyOutDir: true,
    sourcemap: true,
    target: "es2022",
    rollupOptions: { external: [/^laravel-echo(\/.*)?$/] },
  },
});
```
`js/react/vite.config.ts`: как core + `esbuild: { jsx: "automatic" }`, external `[/^react(\/.*)?$/, /^react-dom(\/.*)?$/, /^@axiomasoft\/chatom(\/.*)?$/]`, outDir `dist/react`.
`js/widget/vite.config.ts` — копия `clients/widget/vite.config.ts` с `entry ./index.ts`, `outDir dist/widget` и:
```ts
  resolve: {
    alias: [
      { find: /^@axiomasoft\/chatom\/vue$/, replacement: fileURLToPath(new URL("../vue/index.ts", import.meta.url)) },
      { find: /^@axiomasoft\/chatom$/, replacement: fileURLToPath(new URL("../core/index.ts", import.meta.url)) },
    ],
  },
```
Vitest-конфиги (`js/<sub>/vitest.config.ts`): копии прежних, `include: ["js/<sub>/**/*.test.{ts,tsx}"]` (корень запуска — `packages/core`) и `resolve.alias` как у widget
(тесты работают с исходниками, не с dist). `clientSurface.test.ts`: `repoRoot = join(dirname(…), "../../../../..")`, `indexPath` без изменений (`../index.ts`).

## §P02.7-companions — forum/poll/voice `package.json`

```json
{
  "name": "@axiomasoft/chatom-poll",
  "version": "1.0.0-rc.1",
  "description": "Vue renderer for the chatom.poll node.",
  "license": "MIT",
  "type": "module",
  "sideEffects": ["**/*.css"],
  "files": ["dist"],
  "exports": {
    "./vue": { "types": "./dist/vue/index.d.ts", "import": "./dist/vue/index.js" },
    "./vue/style.css": "./dist/vue/style.css",
    "./package.json": "./package.json"
  },
  "scripts": {
    "build": "vite build -c js/vue/vite.config.ts && vue-tsc -p js/tsconfig.build.json",
    "typecheck": "vue-tsc -p js/tsconfig.json --noEmit",
    "test": "vitest run -c js/vue/vitest.config.ts",
    "lint:package": "publint && attw --pack . --profile esm-only"
  },
  "engines": { "node": ">=22" },
  "peerDependencies": { "@axiomasoft/chatom": "workspace:^", "vue": "^3.3.0" },
  "peerDependenciesMeta": { "vue": { "optional": true } },
  "devDependencies": {
    "@axiomasoft/chatom": "workspace:^",
    "@arethetypeswrong/cli": "^0.18.5", "publint": "^0.3.24",
    "@vitejs/plugin-vue": "^5.2.0", "@vue/test-utils": "^2.4.0", "happy-dom": "^15.11.0",
    "typescript": "^5.7.2", "vite": "^5.4.0", "vitest": "^2.1.8", "vue": "^3.5.0", "vue-tsc": "^2.2.0"
  }
}
```
voice — то же (`@axiomasoft/chatom-voice`, «Vue renderer for the chatom.voice node.»). Выход CSS: vite 5 lib пишет `style.css` в outDir → `dist/vue/style.css`.
forum: exports `.` (`dist/core/index.{d.ts,js}`), `./vue`, `./vue/style.css`, `./package.json`; build = core (vite, external `@axiomasoft/chatom`) + vue (vite, external vue + `@axiomasoft/chatom(-forum)?` subpaths) + `vue-tsc -p js/tsconfig.build.json`;
devDependencies += `"@axiomasoft/chatom-poll": "workspace:^"` (тест компонентов импортирует poll).
Vite externals companions: `[/^vue(\/.*)?$/, /^@axiomasoft\/chatom(-[a-z-]+)?(\/.*)?$/]` (собственный `.`-вход forum/vue подключается по имени `@axiomasoft/chatom-forum` → external).

## §P02.7-root — корень workspace

`package.json` (корень репо):
```json
{
  "name": "chatom-workspace",
  "private": true,
  "type": "module",
  "packageManager": "pnpm@12.6.0",
  "engines": { "node": ">=22" },
  "scripts": {
    "build": "pnpm -r --filter './packages/*' build",
    "typecheck": "pnpm -r typecheck",
    "test": "pnpm -r test",
    "lint:packages": "pnpm -r --filter './packages/*' lint:package"
  }
}
```
`pnpm-workspace.yaml`:
```yaml
packages:
  - packages/*
  - apps/*
allowBuilds:
  esbuild: true
```
`apps/playground/package.json`: `name: playground`, private, зависимости `@axiomasoft/chatom`, `@axiomasoft/chatom-forum`, `@axiomasoft/chatom-poll`, `@axiomasoft/chatom-voice` — `workspace:*`; скрипты прежние.
`.gitignore`: заменить блок `clients/**` на `node_modules/`, `packages/*/dist/`, `apps/*/dist/`, `**/*.tsbuildinfo`, `apps/playground/{test-results,playwright-report,blob-report,playwright/.cache}/`; `pnpm-lock.yaml` **коммитится**.

`packages/<core|forum|poll|voice>/.gitattributes`:
```
/js export-ignore
/package.json export-ignore
/tsconfig*.json export-ignore
/node_modules export-ignore
/dist export-ignore
/tests export-ignore
/phpunit.xml export-ignore
/testbench.yaml export-ignore
/composer-dependency-analyser.php export-ignore
/.gitattributes export-ignore
```
(для пакетов без JS — тот же файл без первых пяти строк; P02.8 добавляет его во все 10 пакетов.)

## §P02.7-ci — `ci.yml` JS

```yaml
      - uses: pnpm/action-setup@v4
      - name: Setup Node
        uses: actions/setup-node@v4
        with:
          node-version: '${{ matrix.node }}' # js matrix.node: ['22', '24']
          cache: pnpm
      - name: JS workspace
        run: |
          bash scripts/check-clients.sh
          pnpm lint:packages
```
(`pnpm/action-setup@v4` читает версию из `packageManager`.) Шаг «Shared contract fixtures and client surface» заменяется этим блоком; job
`typescript-reference-consumer`: тот же setup, `scripts/test-typescript-reference-consumer.sh` → `pnpm --filter @axiomasoft/chatom pack --pack-destination "$ARTIFACTS"` и
`pnpm --filter @axiomasoft/chatom-forum pack …` вместо `npm pack`; проверка `require.resolve` путей `'/clients/client/'` → `'/packages/core/'`.

---

## §P02.8-strict — ownership без baseline

`OwnershipGateTest.php`: удалить чтение/запись `ownership-baseline.json` и env `CHATOM_OWNERSHIP_BASELINE_WRITE`;
тест: `expect($report->violations)->toBe([])`, `expect($registry->overlaps())->toBe([])`, `expect($report->unresolved)->toBe([])`
(если `unresolved_count` в baseline был > 0 — перечислить разрешённые `unresolved` в `extra.chatom.unresolved_allowed` корня с причиной).
Фикстура `stale-baseline` удаляется (понятие baseline исчезло); остальные 3 негативные фикстуры остаются.
`git rm tests/Arch/ownership-baseline.json`.


DA-04 transition: сохранить общий entrypoint `scripts/check-clients.sh` из P01.5; в P02.7 заменить npm install/build на frozen pnpm install и topological build всех пакетов до typecheck/test. Local check-affected и CI вызывают этот же entrypoint; Node 22/24 clean dist acceptance сохраняется.

P02.7 тело общего scripts/check-clients.sh после переезда (корень repo, set -euo pipefail):
`pnpm install --frozen-lockfile`, `pnpm -r --if-present build` (включая playground, без --parallel; pnpm сортирует зависимости),
`pnpm typecheck`, `pnpm test`. CI js matrix 22/24; docs может остаться на 24. check-affected вызывает этот entrypoint
при packages/*/js, package.json, pnpm-workspace.yaml, pnpm-lock.yaml, apps/playground.
