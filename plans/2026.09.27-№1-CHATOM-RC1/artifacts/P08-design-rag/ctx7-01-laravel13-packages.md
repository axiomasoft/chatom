# ctx7-01-laravel13-packages

- **Tool:** context7 (`/laravel/docs/__branch__13.x`, query-docs)
- **Date:** 2026-10-01
- **Query:** package service provider optimizes() optimize commands, AboutCommand::add, loadRoutesFrom, publishesMigrations in Laravel 13 packages documentation

## Answer (as received; snippets kept, prose condensed)

- `packages.md` 13.x — `optimizes(optimize: 'package:optimize', clear: 'package:clear-optimizations')` inside `boot()` when `runningInConsole()`: registers package commands invoked by `optimize` / `optimize:clear`.
- `loadRoutesFrom(__DIR__.'/../routes/web.php')` in `boot()`; "automatically handles route caching" (skips when routes are cached).
- `AboutCommand::add('My Package', fn () => ['Version' => '1.0.0'])` in `boot()`.
- `publishesMigrations([...])` in `boot()`.
- `$this->commands([InstallCommand::class, NetworkCommand::class])` when running in console.

Source: https://github.com/laravel/docs/blob/13.x/packages.md
