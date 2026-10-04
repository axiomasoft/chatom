# pplx-03 — Testbench и config/route/event cache (perplexity-web search, 2026-09-27)

**Запрос:** Orchestra Testbench run config:cache route:cache event:cache optimize in package tests: how to test a Laravel package boots with cached config, testbench CLI and bootstrap/cache location

**Ответ (дословно, сокращены только примеры кода):**

Yes—test this by running Laravel's optimization commands through Testbench's generated Artisan application, then start a fresh Testbench application and assert that your package still boots. The cache files belong to Testbench's Laravel skeleton—not necessarily your package's own bootstrap/cache directory.

## Testbench CLI versus package tests

Testbench serves two related but distinct purposes:
- ./vendor/bin/phpunit (or Pest) runs your package tests using Testbench's in-process Laravel application.
- The testbench CLI runs Artisan commands against Testbench's Laravel skeleton. Its configuration can be supplied through the package-root testbench.yaml.
So ./vendor/bin/testbench config:cache can be useful for trying the commands manually, but it does not by itself prove that a normal package test boots correctly against cached files. The more reliable regression test is to create the cache, tear down the current application, boot a new one, and check the package's registrations.

## Where the cache files go

Laravel resolves cached paths from the running application's bootstrapPath(). In a standard Laravel app, the familiar config cache is bootstrap/cache/config.php; with Testbench, the effective path is under the Laravel skeleton Testbench bootstraps, commonly vendor/orchestra/testbench-core/laravel/bootstrap/cache/. Confirm the exact path for your installed Testbench and Laravel version at runtime rather than assuming it is the package root:
```
dump(app()->bootstrapPath()); dump(app()->getCachedConfigPath()); dump(app()->getCachedRoutesPath()); dump(app()->getCachedEventsPath());
```
The key check is app()->getCachedConfigPath() (and the equivalent route/event methods), since those are the paths Laravel itself consults. Laravel's package guidance also notes that loadRoutesFrom() checks whether routes are cached before loading the package's route file.

## A regression-test pattern

A practical feature test is:
- Run the cache commands against the Testbench application.
- Verify the expected cache files exist at the paths returned by the application.
- Tear down and boot a fresh Testbench application, ensuring it sees those files.
- Assert package behavior: service bindings, config values, event listeners, and routes.
[пример кода опущен]
The reboot step matters: checks against the already-booted application only show that it worked before the caches existed. Testbench's purpose is to load a Laravel application for package-level testing, but exact teardown/reboot hooks can vary by Testbench/Laravel version.
optimize can also be tested, but it runs Laravel's optimization workflow (config, events, routes, and views), so it may include view caching that your targeted test does not need. Also, don't rely on running multiple cache builds sequentially without clearing first: a test should explicitly control and clean up the generated files to avoid leaking cached state into other tests.

**Источники:** laravel.com/framework/docs/packages; github.com/orchestral/testbench-core

**Вывод дизайна:** комбинации кэшей доказываются в реальном consumer-приложении (`scripts/test-consumer-install.sh`, уже делает `config:cache`), а не в in-process Testbench (кэш-файлы — в скелете vendor, перезагрузка приложения зависит от версии). См. `research/P05-design-rag.md` E4.
