# pplx-15-path-repo-ci

- **Tool:** perplexity-web (search)
- **Date:** 2026-10-01
- **Session:** task:plan-design 2026.09.27-№1-CHATOM-RC1 P08 (claude-opus-5-5/high)
- **Query:** Composer path repository symlink option for local example package in monorepo CI, installing into fresh Laravel app with orchestra/testbench workbench or laravel new; minimum-stability dev, versions option
- **Status:** provenance only; contract-changing claims verified in `http-01-registry-probes.md` or marked in `research/P08-design-rag.md`.

## Answer (as received; long code samples and repeated prose condensed)

For monorepo CI, use a path repository with symlink: false if the goal is to install the package into a fresh Laravel app as a realistic consumer would. Keep Testbench's workbench for fast package-level tests; it doesn't replace a separate consumer-install test.
    { "repositories": [ { "type": "path", "url": "../../packages/example", "options": { "symlink": false, "versions": { "acme/example": "dev-main" } } } ], "require": { "acme/example": "dev-main" }, "minimum-stability": "stable", "prefer-stable": true }
Stability: requiring "dev-main" explicitly allows that dependency's dev version; options.versions overrides inference. Avoid pretending a stable 1.0.0 unless testing stable constraints.
CI: package suite with Testbench; separate job: clean Laravel app, configure path repository, composer require, smoke test; symlink:false for the clean-install check. Repositories are root-only configuration: a repository declared inside the package isn't inherited by the consumer app.

Sources: 1. https://getcomposer.org/doc/05-repositories.md 2. https://packages.tools/getting-started
