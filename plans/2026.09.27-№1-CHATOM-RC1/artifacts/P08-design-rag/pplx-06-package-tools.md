# pplx-06-package-tools

- **Tool:** perplexity-web (search)
- **Date:** 2026-10-01
- **Session:** task:plan-design 2026.09.27-№1-CHATOM-RC1 P08 (claude-opus-5-5/high)
- **Query:** spatie/laravel-package-tools latest version 2026 Laravel 13 support, PackageServiceProvider features, pros and cons vs custom base service provider for plugin packages
- **Status:** provenance only; contract-changing claims verified in `http-01-registry-probes.md` or marked in `research/P08-design-rag.md`.

## Answer (as received; long code samples and repeated prose condensed)

На 1 октября 2026 года последняя стабильная версия spatie/laravel-package-tools — 1.93.3; она явно требует illuminate/contracts ^10|^11|^12|^13. Для типичного Laravel-пакета экономит рутинный код; для плагинной платформы с собственным lifecycle и нестандартной регистрацией ресурсов сначала сравнить её соглашения со своим контрактом плагина.

Возможности: configurePackage(Package $package): config, migrations, views, translations, assets; routes, commands, Blade components, view composers; опциональная загрузка миграций; install command; хуки registeringPackage, packageRegistered, bootingPackage, packageBooted.

Плюсы: меньше повторяющегося кода, единообразная публикация ресурсов.
Минусы: зависимость от API и файловых соглашений библиотеки. В плагинной системе важны порядок активации, отключение модуля, проверка capabilities, миграции конкретного плагина, изоляция маршрутов, запрет определённых регистраций — hooks не реализуют эти семантики; их придётся проектировать и тестировать самим (архитектурный вывод, не заявленное ограничение библиотеки).

Рекомендация: для плагинов платформы — собственный PluginServiceProvider/plugin manager задаёт контракт и lifecycle; Spatie — только внутри конкретного плагина, если соглашения подходят. Не делать базовый класс Spatie публичным контрактом платформы. Packagist: PHP ^8.1, Laravel-компоненты ^10–^13.

Sources: 1. https://packagist.org/packages/spatie/laravel-package-tools 2. https://github.com/spatie/laravel-package-tools 3. https://laravel.com/framework/docs/packages
