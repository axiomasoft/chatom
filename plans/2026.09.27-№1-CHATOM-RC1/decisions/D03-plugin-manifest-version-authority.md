---
id: D03
date: 2026-10-01
status: accepted
item: P08.1
items: [P08.1, P08.3, P08.4, P08.5, P08.7, P08.8]
supersedes: []
superseded_by: null
---
# D03 — Composer — единственный источник версий; манифест плагина без `version`/`spi`-constraint

**Actor:** author-choice (claude-opus-5-5/high, plan-design P08) по ресерчу; меняет скелет `phases/P08/P08.md` §Scope 1.
**Evidence:** RAG:✅ `artifacts/P08-design-rag/pplx-02-composer-semver.md` + `http-01-registry-probes.md` (laravel/framework 13.34.0
не требует `composer/semver`); `pplx-16-plugin-manifests.md` (Shopware/Craft/Statamic: совместимость с core и плагинами —
Composer-constraints); `pplx-01-filament-plugins.md` (Filament: нет `requires`; «установлен» ≠ «зарегистрирован»);
`pplx-11-discovery-order.md` (порядок провайдеров — не контракт). RAG:— все пакеты lockstep `self.version` (`packages/*/composer.json`).

## Solution

1. `PluginManifest` = `id`, `package` (Composer-имя), `requires` (список plugin id), `optional` (список plugin id),
   `databases` (поддерживаемые драйверы; пусто = все). Полей `version` и `spi` нет.
2. Совместимость версий core↔плагин и плагин↔плагин обеспечивает только Composer (`require` в `composer.json` плагина).
   Компилятор проверяет **регистрацию и включённость**: каждый `requires` — зарегистрированный и не отключённый плагин,
   иначе ошибка компиляции с обоими id; `optional` — только порядок и условная интеграция.
3. Версия плагина для `chatom:doctor`/`about` читается `Composer\InstalledVersions::getPrettyVersion($manifest->package)`
   (composer-runtime-api ^2.2 гарантирован laravel/framework); отсутствие пакета в `InstalledVersions` (path/неустановленный) →
   `unknown`, не ошибка.
4. Зависимость `composer/semver` в core не добавляется.

## Why

Дублирование constraint в манифесте даёт второй источник правды, который расходится с Composer; разбор constraint требует
`composer/semver`, которого Laravel не гарантирует. Отраслевые плагинные системы на Composer поступают так же.

## Отклонённые варианты

- `spi: '^1.0'` + `composer/semver` в require core — лишняя runtime-зависимость, проверка дублирует Composer.
- Своя узкая реализация `^`/`~` — новый парсер с ошибками на краях (`-rc`, `||`), без выгоды.
