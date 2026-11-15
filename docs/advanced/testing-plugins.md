---
title: Testing plugins
description: Test a chatom plugin with the testkit — the abstract contract suites, the JavaScript harness, schema isolation and the generated node manifest — using the acme-badge tests as the worked example.
---

# Testing plugins

<!-- source: packages/testkit/src/, packages/testkit/js/index.ts, examples/acme-badge/tests/, examples/acme-badge/js/badge.test.ts, examples/echo-bot/tests/ -->

`axiomasoft/chatom-testkit` is the development-only package for plugin authors. It gives you a test case base class that boots chatom on Orchestra Testbench, six abstract **contract suites** that prove the invariants chatom expects from a plugin, and, for the frontend, `@axiomasoft/chatom-testkit` with a node renderer harness. Testkit and core both start at `1.0.0` and then follow independent SemVer. Compatibility follows the declared dependency ranges: `axiomasoft/chatom ^1.0` for Composer and `@axiomasoft/chatom ^1.0.0` for the published npm peer. Its marked classes are SemVer surfaces; see the [testkit rules](/reference/semver-policy#testkit) and the [package page](/packages/testkit/).

The worked example is [`examples/acme-badge`](https://github.com/axiomasoft/chatom/tree/main/examples/acme-badge), described in [Writing a plugin](/advanced/plugins#walkthrough-the-acme-badge-plugin).

## Install

```sh
composer require --dev axiomasoft/chatom-testkit
npm install --save-dev @axiomasoft/chatom-testkit
```

The npm package has optional peers. Install the ones for the framework you test: `vue` and `@vue/test-utils` for Vue, `react`, `react-dom`, `@testing-library/react` and `@testing-library/dom` for React. The harness loads only the selected adapter.

## The base class

Every suite extends `Chatom\Testkit\PackageTestCase`, which extends Orchestra's test case. You supply the providers to boot. The testkit does not install feature packages for you.

```php
use Acme\ChatomBadge\BadgeServiceProvider;
use Chatom\ChatomServiceProvider;

protected function chatomProviders(): array
{
    return [ChatomServiceProvider::class, BadgeServiceProvider::class];
}
```

The base class configures an application key and a `testing` database connection. By default that is SQLite in memory. With `DB_CONNECTION=pgsql` or `mysql` it uses the `DB_*` environment, but only after a guard has confirmed that the database is disposable: the application environment, an explicit test opt-in and a live database-name check must all agree before any destructive work. It also writes the schema migrations of every booted plugin into a temporary directory and migrates them, so an external plugin's tables exist in the test database.

## Choose your suites

| Suite | Use it for | Hooks you provide |
| --- | --- | --- |
| `PluginContractTestCase` | Every plugin | `plugin()` and `chatomProviders()` |
| `NodeContractTestCase` | Every document node | `definition()`, `validPayloads()`, `invalidPayloads()`, `upgradeCases()` for version above 1 |
| `StageContractTestCase` | A pipeline stage | `stage()`, `context()`, `expectedFact()` |
| `OperationContractTestCase` | A plugin operation or a stage that changes the send path | `prepareOperation()`, `performUnauthorizedOperation()`, `effects()` |
| `HandlerContractTestCase` | An interactive node's action handler | `prepareAction()`, `performAction($key, $authorized)`, `effects()` |
| `ProjectionContractTestCase` | A per-viewer projection | `prepareProjection()`, `viewers()`, `projection($viewer)`, `expectedProjection($viewer)` |

All six live in `Chatom\Testkit\Contracts` and run directly under PHPUnit or Pest. Extend the class and implement its hooks; the base class supplies the test methods.

### Plugin suite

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

(`examples/acme-badge/tests/BadgePluginTest.php`.) The suite compiles the plugin with the production graph compiler and enforces the namespace rules and the core SPI exemptions. It runs `config:cache` and `chatom:optimize` and reloads the definitions cache. It migrates and rolls back two independent prefixed spaces, one with bigint ids and one with UUIDv7. Override `schemaSpaceId()` when the plugin belongs to a space other than `default`; the forum uses `forum`. On PostgreSQL and MySQL it requires zero schema doctor findings. SQLite checks structure and rollback, but it cannot prove full column, index and foreign-key definitions or the difference between an integer primary key and an identity, so use a catalog-backed database for that. The suite cleans up its temporary cache and schema spaces, also when an assertion fails.

The protected `graph()` hook declares `Chatom\Plugins\Contracts\GraphView`. It returns the original compiled graph, so concrete overrides remain covariant and cache checks compare every field of the concrete object. The view exposes `order`, `sections`, `agents`, `resourceRoots` and `resourceRoot()`.

### Node suite

```php
use Chatom\Testkit\Contracts\NodeContractTestCase;

final class BadgeNodeTest extends NodeContractTestCase
{
    protected function definition(): NodeDefinition
    {
        return BadgePlugin::node();
    }

    public static function validPayloads(): iterable
    {
        yield 'gold' => [['title' => 'Gold']];
    }

    public static function invalidPayloads(): iterable
    {
        $reason = 'content_invalid:extension_payload_invalid:acme.badge:badge_payload_invalid';
        yield 'missing' => [[], $reason];
        yield 'long' => [['title' => str_repeat('a', 81)], $reason];
    }

    public static function upgradeCases(): iterable
    {
        yield 'label becomes title' => [1, ['label' => 'Gold'], ['title' => 'Gold']];
    }
}
```

`validPayloads()` yields `[data]`, `invalidPayloads()` yields `[data, exact rejection reason]`, and `upgradeCases()` yields `[$fromVersion, $oldData, $expectedCurrentData]` and must cover every past version. The suite checks that the codec round-trips without loss (created with `new`, not resolved from the container), that validation rejects the invalid payloads with the exact reason, that every upgrade case produces the expected data, and that opaque nodes are preserved when the plugin is disabled, including a refusal to edit their contents.

### Stage suite

`examples/acme-badge/tests/BadgeStageTest.php` extends `StageContractTestCase`. `stage()` returns the `StageDefinition`, `context()` a ready `OperationContext`, and `expectedFact()` the fact the stage must put on it. The suite proves the definition is serializable and that the resolved stage produces the expected fact. The example adds ordinary test methods next to the inherited ones, for instance that a blank title is rejected before any projection and puts nothing on the context.

### Operation, handler and projection suites

These three are boundary tests. Drive a real HTTP or service boundary and list everything that must not change in `effects()`: counts of rows, receipts, outbox rows and calls to external spies.

- `OperationContractTestCase`: `performUnauthorizedOperation()` returns a `TestResponse`; the suite expects `403` and an unchanged `effects()`. In the example, an outsider posts a message and nothing is awarded, stored or dispatched (`BadgeOperationTest`).
- `HandlerContractTestCase`: repeating an action key returns the same result without further effects; an action that is not authorized returns `403` without effects, or `404` when the refused caller cannot view the channel (override `unauthorizedCallerCanViewChannel()` to `false` for that fixture).
- `ProjectionContractTestCase`: two viewers with different private state see only their own expected projection.

Use an isolated test database and `RefreshDatabase` for fixtures. The first-party contract tests in `packages/testkit/tests/Contract` and root `tests/Integration/Composition/Packages/*/Contract` show concrete providers and poll actions. `tests/Feature/Testkit/ContractSensitivityTest.php` runs intentionally broken fixtures in separate Pest processes and checks exit status 1 for all ten audit categories; setup errors cannot count as detection.

## Testing a bot

`Chatom\Testkit\Scenarios\AgentScenario` is a reusable scenario for [bots](/advanced/agents). Extend it, supply `chatomProviders()` and `createActors()`, and it checks typed member replies, retries, direct-channel policy, mention boundaries, membership removal, rollback versus commit, draft and revise, and the depth limit. `examples/echo-bot/tests/EchoBotTest.php` is a one-class example; its fixture trait supplies the actors and the provider configuration.

## Helpers

| Class | Use |
| --- | --- |
| `PipelineTesting::stage($app, $stage)` | Add a stage through the plugin graph, with the same checks as a plugin contribution. |
| `DriverTesting::register($app, $type, $name, $factory)` | Install a test driver factory; runtime resolution still checks its contract. |
| `SchemaFixtures` | Apply the real baseline to an isolated test space (`migrate()`, `table()`, `rollback()`). |
| `StagedAttachment::forChannel()` | Prepare attachment data for a send test; no bytes are written. |
| `ContractSchema::assert()`, `assertFile()`, `assertNoUndeclared()` | Validate a payload against a JSON schema. |
| `OpenApiResponse::assert($response, $operationId)` | Validate a real HTTP response against the OpenAPI document and record operation coverage. |

These are helpers for tests. Production code must not use them.

The shipped global helper `extensionsFixture()` declares `Chatom\Documents\Testing\NodeRegistryView`; `spaceRegistryFixture()` accepts and returns `Chatom\Spaces\Testing\SpaceRegistryView`. Both retain the original concrete registry objects, error behavior and container rebinding. Other packages use supported core contracts and the bounded testing ports; implementation-level composition assertions and their worker scripts live in the root suite.

## JavaScript

Test the renderer of a node with `@axiomasoft/chatom-testkit` and your test runner (the example uses Vitest and happy-dom):

```ts
import { nodeFixtures, nodeVersionMatches, renderNode, type NodesManifest } from "@axiomasoft/chatom-testkit";
import { badge } from "./vue/index";
import manifest from "../resources/contracts/nodes.json";

it("matches the PHP node version", () => {
  expect(nodeVersionMatches(badge(), manifest as NodesManifest)).toEqual([]);
});

it("renders v2 text", async () => {
  const { current } = nodeFixtures("acme.badge");
  current.attrs.version = 2;
  current.attrs.data = { title: "Gold" };
  const view = await renderNode(badge(), current, { framework: "vue" });
  try {
    expect(view.element.textContent).toContain("Gold");
  } finally {
    view.unmount();
  }
});
```

`nodeFixtures(slug)` returns fresh `current` (version 1), `future` and `unknown` wire envelopes; set the version and payload that match your plugin. `renderNode(plugin, node, { framework })` renders through the normal content walker and returns `{ element, unmount }`. For a node whose definition is missing or newer than the plugin, it supplies opaque standing so you can check the fallback. Pass `nodes` for real server upgrade or projection fixtures, and `attachments`, message and channel ids or a fake `chat` for interaction checks. The default chat refuses network calls. `unmount()` is idempotent and releases the DOM.

`js/badge.test.ts` in the example also checks that markup in a title is escaped, that the fallback text is shown when the plugin is absent, and that a future-version node stays opaque.

## The node manifest

`resources/contracts/nodes.json` states the nodes a plugin declares and their versions. `nodeVersionMatches` compares it with the JavaScript declaration and reports version differences, declarations missing in either direction, duplicate slugs and mismatched plugin ids. In this repository, `composer generate:node-manifest` boots all first-party providers and regenerates each owner's manifest, and `composer check` runs the generator with `--check`. Change the PHP definition and regenerate; do not edit a manifest by hand. An external plugin like the example keeps its manifest in step by hand and by this test.

## A test run in practice

```bash
cd examples/acme-badge
COMPOSER_ROOT_VERSION=1.0.0 composer install
composer test              # the PHP suites, through Pest
cd ../..
pnpm --filter @acme/chatom-badge test
```

```bash
cd examples/echo-bot
COMPOSER_ROOT_VERSION=1.0.0 composer install
composer test
```

## Related

- [Writing a plugin](/advanced/plugins)
- [Building a bot](/advanced/agents)
- [Testkit package](/packages/testkit/)
