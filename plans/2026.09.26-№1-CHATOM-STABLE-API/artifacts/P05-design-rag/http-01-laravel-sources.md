# http-01 — первичные исходники (curl raw.githubusercontent.com, 2026-09-27)

Файлы скачаны в scratch сессии дизайна; ниже — дословные выдержки с номерами строк.

## 1. laravel/framework `src/Illuminate/Support/ServiceProvider.php` — ветки 12.x и 13.x (идентично, строки 491–502)
```php
    protected function optimizes(?string $optimize = null, ?string $clear = null, ?string $key = null)
    {
        $key = $this->getProviderKey($key);

        if ($optimize) {
            static::$optimizeCommands[$key] = $optimize;
        }

        if ($clear) {
            static::$optimizeClearCommands[$key] = $clear;
        }
    }
```

## 2. `src/Illuminate/Foundation/Console/OptimizeCommand.php` / `OptimizeClearCommand.php` (12.x, 13.x)
- OptimizeCommand.php:66 — `...ServiceProvider::$optimizeCommands,`
- OptimizeClearCommand.php:68 — `...ServiceProvider::$optimizeClearCommands,`

## 3. `src/Illuminate/Queue/Worker.php` + `QueueServiceProvider.php`
- 12.x Worker.php:158 `?callable $resetScope = null,`; :205–206 в `daemon()`-цикле перед `getNextJob`:
  `if (isset($this->resetScope)) { ($this->resetScope)(); }`; `runNextJob()` (:381) сброс не вызывает.
- 13.x Worker.php:216, :261–262 — то же.
- QueueServiceProvider.php (12.x :246–266, 13.x :247–267) — тело `$resetScope`:
```php
            $resetScope = function () use ($app) {
                if (method_exists($app['log'], 'flushSharedContext')) {
                    $app['log']->flushSharedContext();
                }
                if (method_exists($app['log'], 'withoutContext')) {
                    $app['log']->withoutContext();
                }
                if (method_exists($app['db'], 'getConnections')) {
                    foreach ($app['db']->getConnections() as $connection) {
                        $connection->resetTotalQueryDuration();
                        $connection->allowQueryDurationHandlersToRunAgain();
                    }
                }
                $app->forgetScopedInstances();
                Facade::clearResolvedInstances();
                memory_reset_peak_usage();
```

## 4. `src/Illuminate/Foundation/Application.php`
- 12.x :1317 / 13.x :1325 `getCachedConfigPath()` → `$this->normalizeCachePath('APP_CONFIG_CACHE', 'cache/config.php')`.
- 12.x :1379 / 13.x :1387 `normalizeCachePath($key, $default)`: `is_null($env = Env::get($key))` → `$this->bootstrapPath($default)`; иначе абсолютный путь или `basePath($env)`. Метод `protected` — пакет использует `$app->bootstrapPath('cache/…')`.

## 5. orchestral/testbench-core `src/Attributes/WithMigration.php` (ветки 10.x, 11.x)
- :29–30 `new Collection(\func_num_args() > 0 ? \func_get_args() : ['laravel'])` → `->transform(static fn ($type) => \in_array($type, ['cache', 'queue', 'session']) ? 'laravel' : $type)`
  — `queue` = набор миграций скелета `laravel` (в скелете Laravel 11+ таблица `jobs` — `0001_01_01_000002_create_jobs_table.php`; наличие проверяется исполнителем: VERIFY-AT-EXEC в досье §3.9).
