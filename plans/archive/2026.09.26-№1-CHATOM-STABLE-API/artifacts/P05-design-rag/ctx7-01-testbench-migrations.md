# ctx7-01 — Testbench default Laravel migrations (context7, /websites/packages_tools_testbench, 2026-09-27)

**Запрос:** loadLaravelMigrations default migrations included (users, cache, jobs tables) and running queue database driver in Testbench tests

**Ответ (дословно, выдержки):**

### Run additional Laravel migrations with WithMigration parameters
Source: https://packages.tools/testbench/the-basic/databases
Run migrations for additional components (cache, queue, session) by providing parameters to the WithMigration attribute.
```php
use Orchestra\Testbench\Attributes\WithMigration;

#[WithMigration('laravel', 'cache', 'queue')]
#[WithMigration('session')]
class TestCase extends \Orchestra\Testbench\TestCase
{
    //
}
```

### Define Databases > Manually execute migrations > Run Laravel Migrations
By default, Testbench doesn't execute the default Laravel migrations which include `users` and `password_resets` table. In order to run the migration just add the following command:
```php
#[WithMigration]
class TestCase extends \Orchestra\Testbench\TestCase {}
```
You can also run migrations for `cache`, `queue`, `notifications` or `session` by providing additional paramters to `Orchestra\Testbench\Attributes\WithMigration` attribute.

**Первичная проверка:** `http-01-laravel-sources.md` §5 (testbench-core 10.x/11.x `WithMigration`: `cache|queue|session` → `laravel`).
