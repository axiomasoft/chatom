# P08 — синтез внешнего ресерча (design, 2026-10-01)

Captures: `artifacts/P08-design-rag/` (индекс — `README.md`). Ответ поисковика — провенанс; утверждения, меняющие контракт,
подтверждены первичным источником (`http-01`, context7 из репозитория laravel/docs 13.x) или репозиторием (`RAG:—`).

## Решения P08, зависящие от внешних фактов (план §2 п.1)

| # | Решение | Вывод | Источник | Влияние на контракт |
|:--|:--|:--|:--|:--|
| E1 | Нужны ли в манифесте зависимости плагинов и чем они отличаются от Composer | Filament: `requires` нет; «пакет установлен» ≠ «плагин подключён» — проверка регистрации в рантайме нужна отдельно | pplx-01 | D03 п.2: компилятор проверяет регистрацию/включённость `requires`, не версии |
| E2 | Проверять ли SPI-constraint (`spi: '^1.0'`) в рантайме | `composer/semver` не зависимость laravel/framework (13.34.0: только `composer-runtime-api ^2.2`); Shopware/Craft/Statamic совместимость с core и плагинами — Composer-constraints | pplx-02, pplx-16, http-01 ✅ | D03: полей `version`/`spi` нет; версия для diagnostics — `InstalledVersions::getPrettyVersion` |
| E3 | Как кэшировать граф | `ServiceProvider::optimizes()` есть с Laravel 11; в репо уже `optimizes(optimize: 'chatom:optimize', clear: 'chatom:clear')` (`ChatomServiceProvider.php:386`) | pplx-03, ctx7-01 ✅, RAG:— | граф — поле `RuntimeDefinitions`, кэш тем же `chatom:optimize`; новой команды нет |
| E4 | Политика неизвестных узлов и версий | Хранить исходный JSON без нормализации; миграции узлов — пошаговые чистые функции v1→v2 до разбора; неизвестное — opaque, отображать placeholder, не терять при редактировании | pplx-04 | §Ex-7 таблица; edit сохраняет unknown только неизменным; апгрейдеры — `NodeUpgrader` pure |
| E5 | Lazy vs eager апгрейд payload | Upcast при чтении сохраняет исходник; eager — для производительности/инструментов, риск и координация | pplx-05 | lazy в view, persist при edit, eager — отдельная команда с `--dry-run` и оптимистичным `revision` |
| E6 | Базовый провайдер плагина: spatie/laravel-package-tools или свой | 1.93.3 поддерживает L13; рекомендация — платформенный lifecycle своим контрактом, Spatie не делать публичной базой | pplx-06, http-01 ✅ | D-P08-03: без зависимости; плагин = `Plugin` + обычный provider (`Plugins::add`), шаблон в docs |
| E7 | Анти-цикл ботов | Slack `bot_id`/`bot_message`, Discord `author.bot`, Matrix — идемпотентность по txnId; явный allowlist для bot-to-bot | pplx-07; PLAN2 `pplx-16-bot-actors.md` | §Ex-11: `origin==Agent` не триггерит (allowlist пуст), лимит глубины, идемпотентность по id триггера |
| E8 | Гарантии очереди для agent job | `afterCommit` не атомарен с брокером; `ShouldBeUnique` не exactly-once; `#[UniqueFor]` — форма 13.x | pplx-08, ctx7-02 ✅ | дедупликация — receipt send с ключом `agent:<agent>:<msg>`; `$uniqueFor` свойство (L12+L13); потеря job после commit — `chatom:redrive`-аналог вне 1.0 (риск в досье §6) |
| E9 | Форма testkit | Pest 5.3.0 (PHP ^8.4, PHPUnit ^13.3.6); переносимые наборы — абстрактные PHPUnit test case с фабрикой, запускаются и Pest | pplx-09, http-01 ✅ | §Ex-9: `*ContractTestCase` абстрактные классы; Pest-функции — тонкая обёртка |
| E10 | JS registry | per-app registry (не module singleton), дубликат — ошибка, `replace` явно; fallback сохраняет тип и данные | pplx-10 | §Ex-8: `createChatom({plugins})` / `ChatomProvider`, `ChatomRegistryError` |
| E11 | Детерминизм порядка плагинов | порядок discovery провайдеров — не контракт; нужен явный граф | pplx-11 | §Ex-2 п.4: topo-sort + tie-break по id |
| E12 | Можно ли использовать PHP 8.5 синтаксис | 8.5 стабилен с 2025-11-20, но core `php: ^8.4` | pplx-12; RAG:— `packages/core/composer.json` | запрещено: `clone with`, `|>`, `#[\NoDiscard]` (Rector set 8.4) |
| E13 | Поэтапный ответ агента | Slack ввёл нативный streaming (start/append/stop); `chat.update`-правки — fallback, тяжелее | pplx-13 | 1.0: draft→revise через edit-операцию (revision), SPI `AgentReply::{draft,revise}` не закрывает путь к стримингу позже (D31 п.4) |
| E14 | Типы payload узлов TS из JSON Schema | json-schema-to-typescript 16.0.0: 2020-12 частично (`prefixItems`, `$dynamicRef` игнор) | pplx-14, http-01 ✅ | генерация TS — P10.4; в P08 payload-схемы узлов пишутся без `prefixItems`/`$dynamicRef` (правило в docs plugin guide) |
| E15 | CI-доказательство внешнего плагина | path-repo `symlink:false` в чистом приложении; repositories — только root | pplx-15 | §Ex-10: строка consumer matrix, path-repo в созданном приложении |
| E16 | config-cache / L13 изменения для провайдеров | closures в config ломают `config:cache`; `tagged()` — порядок регистрации; L13 `Manager::extend` callback bound к manager | pplx-17 | registrar без closures; consumers читают graph (не теги); `ChatManager::extend` удаляется (наш класс не `Illuminate\Support\Manager`, RAG:— `ChatManager.php:35 final class ChatManager`) |

## Не искалось (репозиторные факты и внутренние решения)

Все факты кода — `artifacts/P08-design/facts/*` (команда воспроизведения в первой строке каждого файла): точки `LegacyRegistration`,
регистрации провайдеров, residue-владельцы, классифицированные типы, JS-реестры, размеры пакетов. Решения PLAN2 (D16–D33) и D01–D04 этого плана.
