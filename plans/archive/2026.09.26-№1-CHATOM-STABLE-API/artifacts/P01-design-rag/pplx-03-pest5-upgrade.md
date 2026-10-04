# pplx-03 — perplexity search, 2026-09-26

**Query:** Pest 5 upgrade guide from Pest 4: breaking changes, PHPUnit 13, PHP 8.4 requirement, type-coverage plugin, --mutate, arch presets changes

**Answer (verbatim):**

```
Short version: Pest 5 looks like a low-friction upgrade from Pest 4 at the Pest API level, but it raises the platform to PHP 8.4 and moves the underlying runner to PHPUnit 13. The official upgrade guide lists dependency updates and PHPUnit 13 compatibility as the migration points; it does not document new Pest-level breaking API changes for 4→5.

## What to change
- Update pestphp/pest from ^4.0 to ^5.0.
- Update Pest-maintained plugins you use—such as pest-plugin-laravel—to ^5.0.
- Ensure the PHP runtime used by local development, CI, and deployment is PHP 8.4 or newer.
- Run the suite and address compatibility issues from PHPUnit 13. Pest's guide flags those changes as the main potential source of test-suite impact.

## Practical migration sequence
- Check that PHP 8.4 is available in every environment that installs or runs the test dependencies.
- Update Pest and its maintained plugins to major version 5, then let Composer resolve the PHPUnit 13-compatible dependency set.
- Run the full test suite, then inspect failures involving direct PHPUnit usage, test configuration, or third-party plugins.
- Separately verify --type-coverage, --mutate, and architecture tests if your project uses them.
One distinction worth keeping clear: --type-coverage reports type-declaration coverage, whereas Pest's new PHPStan plugin provides static-analysis support for Pest tests.

Sources: pestphp.com/docs/upgrade-guide; pestphp.com/docs/cli-api-reference; pestphp.com/docs/arch-testing
```

Подтверждение — `http-01` §Pest upgrade guide (docs 5.x) и §Packagist (pest v5.2.1, плагины v5).
