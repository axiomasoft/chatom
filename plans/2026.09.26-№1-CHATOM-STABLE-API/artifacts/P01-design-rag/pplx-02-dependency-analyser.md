# pplx-02 — perplexity search, 2026-09-26

**Query:** shipmonk/composer-dependency-analyser monorepo usage: run per package with --composer-json, config file composer-dependency-analyser.php, requires vendor dir installed, shadow and unused dependency detection, path repositories

**Answer (verbatim):**

```
For a monorepo, you can run ShipMonk's analyser against each package by passing that package's composer.json with --composer-json. The key caveat: the analyser needs the package's dependencies and autoloader to be installed; pointing at a manifest alone does not install them.

## Per-package invocation
vendor/bin/composer-dependency-analyser \ --composer-json packages/billing/composer.json \ --config packages/billing/composer-dependency-analyser.php
--composer-json selects the Composer manifest to analyse, and --config selects a custom config file. The analyser scans paths from that manifest's autoload and autoload-dev sections. A config named composer-dependency-analyser.php is auto-loaded when it is in the current working directory; using --config avoids relying on the working directory when looping over packages.

## Installed dependencies and autoloading
Treat the package as needing a working Composer installation: the analyser resolves symbols through Composer's autoloader, so run Composer install/update for the relevant package or workspace before analysis. … Verify against your layout rather than assuming --composer-json also selects or builds a package-specific vendor directory.

## What it detects
- Unused dependencies … - Shadow dependencies … - Misplaced dependencies …
It scans autoloaded paths, so code outside those paths—or dependency usage only expressed in non-PHP configuration—may need explicit scan paths or addForceUsedSymbols().

## Config and path repositories
return (new Configuration()) ->addPathToScan(__DIR__ . '/src') ->addPathToExclude(__DIR__ . '/tests/fixtures') ->ignoreErrorsOnPackage('vendor/known-unused-package', [ ErrorType::UNUSED_DEPENDENCY, ]);
The README describes --composer-json for analysing a codebase elsewhere, but does not document special handling or limitations for Composer path repositories. …

Sources: github.com/shipmonk-rnd/composer-dependency-analyser
```

Подтверждение — `http-01` §composer-dependency-analyser README (L52, L65, L77, L83–85, L118–127, L173).
