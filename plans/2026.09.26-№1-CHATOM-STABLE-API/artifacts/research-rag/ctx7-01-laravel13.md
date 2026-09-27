# ctx7-01 — context7 `/websites/laravel_13_x`, 2026-09-26

## Query A: Package service provider loadMigrationsFrom vs publishesMigrations; registering migration paths; migrations running on a specific database connection

Excerpts (verbatim):

- Publishing Package Migrations (laravel.com/docs/13.x/packages):
```php
public function boot(): void
{
    $this->publishesMigrations([
        __DIR__.'/../database/migrations' => database_path('migrations'),
    ]);
}
```
"Informs Laravel that the package contains database migrations, automatically updating timestamps when published."
- Set a custom migration connection (laravel.com/docs/13.x/migrations):
```php
protected $connection = 'pgsql';
```
"By default, migrations use the application's primary database connection. If a migration needs to interact with a different database, you can specify the connection by setting the $connection property within the migration class."
- Service Providers: "Service providers serve as the connection point between a package and Laravel… binding items into Laravel's service container and instructing Laravel where to load package resources."
- Publishing File Groups: tagged publishables, `vendor:publish --tag`.

## Query B: Encryption key rotation APP_PREVIOUS_KEYS and encrypted Eloquent cast

- laravel.com/docs/13.x/encryption: `APP_PREVIOUS_KEYS` — comma-delimited list of old keys. "When APP_PREVIOUS_KEYS is set, Laravel always uses the current key for encryption. For decryption, Laravel first tries the current key, and if that fails, it attempts to decrypt using each of the previous keys until one succeeds."
- laravel.com/docs/13.x/eloquent-mutators (Encrypted Casting > Key Rotation): encrypted casts use `app.key`; graceful rotation supported.

## Query C: package service provider optimizes method

- laravel.com/docs/13.x/packages (Optimize Commands):
```php
public function boot(): void
{
    if ($this->app->runningInConsole()) {
        $this->optimizes(
            optimize: 'package:optimize',
            clear: 'package:clear-optimizations',
        );
    }
}
```
"Packages can hook into Laravel's optimization lifecycle by registering custom commands that execute during the optimize and optimize:clear operations."
- Commands registered in `boot()` under `runningInConsole()`.
