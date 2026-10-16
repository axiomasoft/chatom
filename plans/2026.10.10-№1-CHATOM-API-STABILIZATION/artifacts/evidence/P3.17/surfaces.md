# P3.17 — строки карты перехода вне php-api.json (transition-map.json → surfaces), база 13cf1241 + рабочее дерево P3.17

Источник строк: `scripts/api-transition-map.php` SURFACES → `tests/Fixtures/Api/transition-map.json` `surfaces` (26: 12 P1/P2 из P2.20 + 14 P3). Каждая `verify` выполнена на этом дереве отдельной командой или покрыта полным прогоном: V4 `scripts/t all` (sqlite+pgsql+mysql), V5 `composer check`, V6 `pnpm quality:js`, V7 `bash scripts/test-consumer-install.sh`, S-packages `composer test:packages` (core + модули + testkit).

## Машинная сверка baseline 1f3dd861 → дерево (`tools/surfaces_diff.py`, результат `surfaces-diff.json`)

| поверхность | baseline → сейчас | изменения | строка карты |
|:--|:--|:--|:--|
| REST операции (openapi всех owners) | 48 → 48 | 0 добавлено/удалено; 5 сменили owner presence/search → core (`GET channels/{channel}/online`, `…/search`, `POST …/typing/start`, `…/typing/stop`, `POST presence/heartbeat`) | config-cli «presence/typing/search routes → chatom.route.endpoints» (P3), identities#routes owner core |
| REST тела | — | только `GET …/online`: `$ref` `urn:chatom:schema:presence:json-schema/online` → `urn:chatom:schema:core:…`; тела 4 схем побайтно равны без `$id` | **D35** (новая строка rest-events P3) |
| config keys (config-schema всех owners) | 65 → 70 | +`chatom.modules`, +`chatom.route.endpoints`, +`chatom.broadcasting.max_payload_bytes`, +`chatom.http.space_selector`, +`chatom.tenancy.context`, +`chatom-forum.models`, +`chatom-forum.features`; −`chatom-broadcasting.max_payload_bytes`, −`chatom-webhooks.enabled`; changed `chatom-webhooks.max_redirects` | все в config-cli/rest-events (P1/P2/P3) и в platform rows ApiTransitionMapTest |
| CLI | — | commands в platform rows (chatom:relay core, webhooks:redrive/retry/register/list/show/rotate/disable, −chatom:redrive) | ApiTransitionMapTest platform (V1) + `tests/Fixtures/Identities/commands.json` (V4) |
| npm exports | 30 → 27 | −19 (`@axiomasoft/chatom-{attachments,poll,voice-message,forum}/*`, вкл. 4 `./package.json`), +16 (`@axiomasoft/chatom/{attachments,poll,voice-message,forum}/*`) | upgrade-map#js (P3); `./package.json` subpath пакетов уходит вместе с пакетом, у `@axiomasoft/chatom` он остаётся |

Неучтённых изменений нет. Найдено отставание карты от кода → D35 (testkit `tearDownInteractsWithMigrations` вместо `resolveApplicationConfiguration`; owner-префикс `$id` схем presence-эндпоинтов).

## Строки P3 (новые в SURFACES)

| # | surface | строка | verify | результат | лог |
|:--|:--|:--|:--|:--|:--|
| 13 | composer | companion-пакеты и full удалены | PackageGraphTest + consumer install | V4 exit 0; V7 (см. obligations) | V4.log, V7.log |
| 14 | composer | установка пакета не включает модуль | ModuleActivationTest, ModuleBootstrapCacheTest | V4 exit 0 (3 движка) | V4.log |
| 15 | config | providers adapters ушли из bootstrap/providers.php | ProviderRegistrationTest, PackageGraphTest | V4 exit 0 | V4.log |
| 16 | rest | routes по chatom.route.endpoints | `scripts/t sqlite -p core --filter=EndpointGroup` | 3 passed, exit 0 | S-endpoints.log |
| 17 | rest | `$id` схем presence → core (D35) | `composer test:contracts` | V5 exit 0 | V5.log |
| 18 | config | chatom-broadcasting → chatom.broadcasting.max_payload_bytes | `composer test:config-schema` | V5 exit 0 | V5.log |
| 19 | cli | chatom:repair --scan (D32) | RepairScanTest | V4 exit 0 | V4.log |
| 20 | cli | drain очереди перед удалением; job неактивного модуля без эффекта | rehearsal на 3 движках | V4 exit 0 | V4.log |
| 21–24 | js | import map attachments/poll/voice-message/forum | `pnpm quality:js && node scripts/check-js-pack.mjs` | V6 exit 0; S-jspack exit 0 | V6.log, S-jspack.log |
| 25 | js | createAttachmentsClient | `pnpm quality:js` | V6 exit 0 | V6.log |
| 26 | js | Vue useAttachments → attachments/vue | `pnpm quality:js` | V6 exit 0 | V6.log |

Строки 1–12 (P1/P2) повторены этим же деревом: Security/Golden/MemberEndpoints/StrictBody/Realtime/Contracts — V4; error-codes/contracts — V5; webhooks module tests — S-packages (core suite включает `modules/*/tests`); JS — V6.

CHANGELOG Unreleased: все строки P3 upgrade-map присутствуют (packaging ×6, npm ×2, routes, config broadcasting, repair --scan); добавлены drain-порядок и `$id` (D35).
