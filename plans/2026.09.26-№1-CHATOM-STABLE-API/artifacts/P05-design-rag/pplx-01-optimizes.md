# pplx-01 — ServiceProvider::optimizes() (perplexity-web search, 2026-09-27)

**Запрос:** Laravel ServiceProvider optimizes() method signature: which Laravel version introduced it, does it exist in Laravel 12 and 13, and how do `php artisan optimize` and `optimize:clear` invoke the registered package commands?

**Ответ (дословно):**

ServiceProvider::optimizes() was introduced in Laravel 11.27.0. It exists in Laravel 12 and 13, with the signature protected function optimizes(?string $optimize = null, ?string $clear = null, ?string $key = null): void.

## Registration

Call it from your provider's boot() method, typically only in console contexts:
```
$this->optimizes( optimize: 'package:optimize', clear: 'package:clear-optimizations', );
```
Laravel stores the optimize and clear command names in separate static ServiceProvider registries. The optional key identifies the entry; if omitted, Laravel derives it from the provider class name.

## How the commands run

- php artisan optimize builds a task list containing Laravel's standard cache commands—config:cache, event:cache, route:cache, and view:cache—then appends the registered package optimize commands. It runs each task through Artisan as a subcommand.
- php artisan optimize:clear similarly runs Laravel's built-in cache-clearing tasks and the commands registered for clearing optimizations.
- For optimize, --except can skip tasks by their registry key or command name.
So these package commands are not automatically registered just because they are named in optimizes(); they need to be valid Artisan commands by the time Artisan runs them. optimizes() adds them to the aggregate optimize/clear task lists, which then invoke them.

**Источники:** github.com/laravel/framework/blob/11.x/src/Illuminate/Support/ServiceProvider.php; …/Foundation/Console/OptimizeCommand.php

**Первичная проверка:** `http-01-laravel-sources.md` §1–§2 (12.x и 13.x).
