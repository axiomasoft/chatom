---
title: Testkit
description: The development-only testkit for chatom plugin authors — Testbench base class, contract suites, helpers and the JavaScript node harness — and its SemVer status.
outline: [2, 3]
---
<!-- Generated from packages/testkit/docs/index.md by scripts/docs/sync-package-docs.php. Edit the source. -->

# Testkit

`axiomasoft/chatom-testkit` and `@axiomasoft/chatom-testkit` are the development-only packages for people who write chatom plugins. They give you:

- an isolated PHP harness (`Chatom\Testkit\PackageTestCase`) that boots chatom on Orchestra Testbench;
- six abstract contract suites in `Chatom\Testkit\Contracts` that prove what chatom expects of a plugin, a node, a stage, an operation, an action handler and a viewer projection;
- `Chatom\Testkit\Scenarios\AgentScenario`, a reusable scenario for bots;
- small helpers for stages, drivers, schema fixtures, attachments, JSON schemas and OpenAPI responses;
- `renderNode`, `nodeFixtures` and `nodeVersionMatches` for testing a Vue or React node renderer.

Feature packages are not installed for you; you pass the providers your test needs.

## Install

```sh
composer require --dev axiomasoft/chatom-testkit
npm install --save-dev @axiomasoft/chatom @axiomasoft/chatom-testkit
```

Install the Composer package as a `require-dev` dependency only. For the npm package, add the peers of the framework you test: `vue` with `@vue/test-utils`, or `react` and `react-dom` with `@testing-library/react` and `@testing-library/dom`. All of them are optional peers, and the harness loads only the adapter you select.

Testkit starts at `1.0.0` and is versioned independently. Its Composer dependency is `axiomasoft/chatom ^1.0`, and its npm peer is `@axiomasoft/chatom ^1.0.0` in the published package.

## Usage

Extend a suite, name your providers and implement its hooks:

```php
use Chatom\Testkit\Contracts\PluginContractTestCase;

final class BadgePluginTest extends PluginContractTestCase
{
    protected function plugin(): string
    {
        return BadgePlugin::class;
    }

    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, BadgeServiceProvider::class];
    }
}
```

The suites, their hooks and what each one proves, the JavaScript harness and the node manifest are described in [Testing plugins](/advanced/testing-plugins). The complete working example is `examples/acme-badge`, explained in [Writing a plugin](/advanced/plugins#walkthrough-the-acme-badge-plugin).

The plugin suite's protected `graph()` hook declares the compatible `GraphView` interface and retains the concrete graph. Shipped registry helpers use compatible `NodeRegistryView` and `SpaceRegistryView` declarations; their concrete objects and behavior are preserved. See [Testing plugins](/advanced/testing-plugins#plugin-suite).

## Stability

The marked classes of the testkit are SemVer surfaces, listed in `packages/testkit/resources/contracts/php-api.json`:

- the **contract suites** are abstract classes that plugin tests extend. A new abstract method or a changed hook signature is a breaking change;
- the **helpers, fixtures, scenarios and exceptions** follow the rules of the public API. `PackageTestCase` and `AgentScenario` are also extended by plugin tests, so their `protected` hooks follow the abstract-class rule;
- a **new assertion** in a contract suite is a minor change only when it enforces an already documented requirement. A new obligation on plugins is a major change, or ships as a separate opt-in suite;
- unmarked and `Internal` classes, and the global helper functions, carry no promise.

The full rules are in the [SemVer policy](/reference/semver-policy#testkit).

## Safety

The base class refuses to run destructive work on a database that is not provably disposable. On PostgreSQL and MySQL it needs the test environment, an explicit opt-in and a matching live database name; SQLite in memory is the default (dev-only). Do not point a test at a shared or production database.

## Related

- [Testing plugins](/advanced/testing-plugins)
- [Writing a plugin](/advanced/plugins)
- [Building a bot](/advanced/agents)

## Query to index

This package owns no tables.
