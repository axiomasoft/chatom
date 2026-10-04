# pplx-01-filament-plugins

- **Tool:** perplexity-web (search)
- **Date:** 2026-10-01
- **Session:** task:plan-design 2026.09.27-№1-CHATOM-RC1 P08 (claude-opus-5-5/high)
- **Query:** Filament PHP v4 plugin system: Plugin interface getId register boot Panel, how plugins are registered, dependency between plugins, best practices 2026
- **Status:** provenance only; contract-changing claims verified in `http-01-registry-probes.md` or marked in `research/P08-design-rag.md`.

## Answer (as received; long code samples and repeated prose condensed)

В Filament 4 plugin — это обычный Laravel package плюс класс, реализующий Filament\Contracts\Plugin. Класс подключается к конкретной панели через ->plugin(...) или ->plugins([...]); register() настраивает панель, а boot() выполняется, когда эта панель используется. Сам Filament не задаёт отдельного механизма декларации зависимостей между плагинами — их лучше моделировать через Composer-зависимости пакетов и явную проверку наличия другого plugin на панели.

Контракт: getId() — уникальный стабильный ID; register(Panel) добавляет resources/pages/widgets/темы/render hooks; boot(Panel) — инициализация при использовании панели.
Подключение: ->plugin(ReportsPlugin::make()) в PanelProvider; make(): return app(static::class).

Зависимости между плагинами: встроенного поля requires или графа зависимостей нет.
- Пакет B не может работать без пакета A → composer.json require с диапазоном версий. Это гарантирует установку PHP-пакета, но само по себе не добавляет plugin A в каждую панель.
- B может работать только на панелях, где включён A → проверять наличие A у $panel в register()/boot() и выдавать понятную ошибку.
- B просто интегрируется с A → опциональная интеграция.
В документации Filament 5 показан доступ к плагинам панели по ID через hasPlugin() и getPlugin(); на v4 проверять наличие в установленной версии.

Рекомендации: не связывать плагины через внутренние классы; проверять зависимости per-panel (пакет может быть установлен, но plugin не подключён); не использовать глобальное состояние для panel-specific конфигурации; extra.laravel.providers — регистрация provider, не panel plugin. Текущая документация — 5.x.

Sources: 1. https://filamentphp.com/docs/4.x/plugins/panel-plugins
