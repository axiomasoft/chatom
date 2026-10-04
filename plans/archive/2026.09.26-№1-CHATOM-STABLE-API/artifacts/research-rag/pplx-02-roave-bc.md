# pplx-02 — perplexity search, 2026-09-26

**Query:** roave/backward-compatibility-check latest version 2026 PHP 8.4 8.5 support, how to use in a monorepo with multiple composer packages, excluding @internal classes

**Answer (verbatim):**

As of September 26, 2026, the latest stable release I found is roave/backward-compatibility-check 8.22.0. Its published constraints require PHP ~8.4.0 || ~8.5.0—so it supports PHP 8.4 and 8.5, but not PHP 8.3 or 8.6 under that release’s constraints.

## Multiple Composer packages

Roave BC Check analyzes the Composer project it runs in: it expects that project’s composer.json autoload configuration to cover the source paths being checked. It does not document an option to select a package within a monorepo.
If each package has its own composer.json, the practical approach is to run a separate check from each package directory, using that package’s own version tags/references and Composer autoload configuration:
```
cd packages/package-a composer install ../../vendor/bin/roave-backward-compatibility-check --from=1.2.3
```
That executable path is only an example: use the actual location of the installed binary in your repository. If you use a single root Composer project instead, its autoload mappings need to include the source directories for the package(s) you want analyzed; the tool’s docs require all analyzed source paths to be covered by autoload.
The automatic mode compares the last minor-version tag with HEAD, and expects SemVer-style x.y.z tags. In a monorepo with independent package release histories, explicit --from references and one invocation per package avoid relying on a repository-wide “latest tag” that may belong to a different package. Fetch tags in CI (fetch-depth: 0).

## Excluding @internal

Don’t assume that @internal annotations are excluded automatically by Roave’s checker. Its documented configuration is a baseline of regexes that ignore matching reported findings; it does not document a setting to omit all internal classes from analysis.
You can add a baseline regex for specific known findings, but that suppresses matching reports—it is not the same as declaring every @internal class outside your BC promise. The project has an issue specifically asking about skipping @internal classes, which is a sign to verify behavior against your installed version rather than rely on PHP’s or another project’s interpretation of the annotation.
```
<?xml version="1.0" encoding="UTF-8" ?> <roave-bc-check xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="vendor/roave/backward-compatibility-check/resources/schema.xsd"> <baseline> <ignored-regex>#\[BC\] CHANGED: exact finding text to ignore#</ignored-regex> </baseline> </roave-bc-check>
```
For a broad “ignore all @internal API” policy, first test the actual report and configuration behavior on your version; a regex baseline may be brittle as finding text changes. Another option is to keep internal implementation outside the package’s public autoloaded source paths, if that fits your architecture. The official assumptions state that analysis is based on Composer autoloaded sources.

## Install and run

```
composer require --dev roave/backward-compatibility-check:^8.22 vendor/bin/roave-backward-compatibility-check --from=1.2.3
```
Use --format=github-actions in CI for annotations, or --format=markdown to generate a report. Ensure CI fetches tags before running the check.

Sources:
1. packagist.org/packages/roave/backward-compatibility-check
2. github.com/Roave/BackwardCompatibilityCheck
3. github.com/Roave/BackwardCompatibilityCheck/issues/160
