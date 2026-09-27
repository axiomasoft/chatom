# ctx7-02 — context7 `/websites/packages_tools_testbench`, 2026-09-26

**Query:** workbench setup, defineDatabaseMigrations, WithWorkbench, testing package migrations and package discovery

Excerpts (verbatim, packages.tools/testbench):

- `vendor/bin/testbench workbench:install` — scaffold recommended setup.
- `WithWorkbench` trait in TestCase enables `testbench.yaml`:
```php
use Orchestra\Testbench\Concerns\WithWorkbench;
class TestCase extends \Orchestra\Testbench\TestCase { use WithWorkbench; }
```
- `testbench.yaml`:
```yaml
providers:
  - Laravel\Sanctum\SanctumServiceProvider
  - Workbench\App\Providers\WorkbenchServiceProvider
```
- Testing-only migrations: `defineDatabaseMigrations() { $this->loadMigrationsFrom(workbench_path('database/migrations')); }`
- `RefreshDatabase` "automatically run package migrations defined through the package's service provider."
