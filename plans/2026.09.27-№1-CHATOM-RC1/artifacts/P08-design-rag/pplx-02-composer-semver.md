# pplx-02-composer-semver

- **Tool:** perplexity-web (search)
- **Date:** 2026-10-01
- **Session:** task:plan-design 2026.09.27-№1-CHATOM-RC1 P08 (claude-opus-5-5/high)
- **Query:** Is composer/semver a dependency of laravel/framework 12 or 13? Composer\InstalledVersions::satisfies VersionParser runtime availability in Laravel application, composer-runtime-api 2.2
- **Status:** provenance only; contract-changing claims verified in `http-01-registry-probes.md` or marked in `research/P08-design-rag.md`.

## Answer (as received; long code samples and repeated prose condensed)

No—composer/semver is not a declared runtime dependency of either laravel/framework 12 or 13. Both framework branches require composer-runtime-api: ^2.2; that requirement does not itself install or guarantee the Composer\Semver\VersionParser class.
Composer\InstalledVersions is different: Composer provides it through the Composer autoloader, and it has been available since composer-runtime-api 2.0. But Composer's documentation explicitly says that using InstalledVersions::satisfies() with new Composer\Semver\VersionParser requires your project to require composer/semver: ^3.0.
So, in a Laravel app:
- Composer\InstalledVersions: available with Laravel's composer-runtime-api ^2.2 requirement, assuming the app uses Composer's generated autoloader.
- Composer\Semver\VersionParser: don't rely on Laravel to provide it transitively; add composer/semver to your application's own require if your code uses it.
    composer require composer/semver:^3.0
That direct requirement also makes the dependency explicit and robust if Laravel's dependency set changes.

Sources: 1. https://getcomposer.org/doc/07-runtime.md
