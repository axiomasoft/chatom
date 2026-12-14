---
title: API layers
description: Which chatom types applications call, which plugins and integrations implement or call, which are internal, and how the boundary is enforced.
outline: [2, 3]
---

# API layers

Every production PHP type in chatom belongs to exactly one layer. The layer decides who may use the type and
what the [SemVer policy](/reference/semver-policy) promises about it. The [PHP public API](/reference/public-api)
page lists every classified type with its signatures, grouped by Composer package and layer.

| Layer | Marker | Used by | Promise |
| --- | --- | --- | --- |
| Application API | `#[Api]` | Your application: the `Chatom` facade, its module interfaces, commands, queries, views, enums and exceptions | Callers' code keeps working within a major |
| Extension SPI, implement | `#[Spi(kind: SpiKind::Implement)]` | Code you write for chatom to call: actor providers, space providers, plugins, document node codecs, drivers | No new abstract method within a major; a new capability is a new interface |
| Extension SPI, call | `#[Spi(kind: SpiKind::Call)]` | Services a plugin may call: the plugin registrar, operation stages, the testkit | Same as Application API, with its own changelog section |
| Internal | namespace contains `\Internal\` | chatom itself | None. Repositories, Eloquent models, pipelines and adapters are internal even when PHP lets you load them |

## Application API

Applications call module interfaces through the facade, `Chatom::channels()`, `Chatom::messages()` and so on.
Their methods take public commands (`CreateChannel`, `SendMessage`), identifiers (`ChannelId`, `ActorRef`)
and return immutable views or pages. Applications call these interfaces and never implement them, which is why
adding a method to one is a minor change.

A feature package's types exist only when that package is installed. Each section of the generated inventory
names its package.

Core is `axiomasoft/chatom`. Attachments, poll, voice-message, webhooks and forum are separate
`axiomasoft/chatom-<slug>` packages; `axiomasoft/chatom-testkit` is development-only. The
[PHP export inventory](/reference/php-exports) lists all seven Composer packages. The
[TypeScript export inventory](/reference/ts-exports) lists core and the five companion npm
packages from their own export maps; webhooks has no npm package. Feature imports use
`@axiomasoft/chatom-<slug>` rather than core subpaths.

## Extension SPI

`SpiKind::Implement` types are contracts you implement and register through config or the owning package's registrar,
for example `actors.providers`, `spaces` or `PluginRegistrar::node()`. Adding even an optional parameter to such
an interface breaks every implementation, so chatom does not do it within a major. New behaviour arrives as a
separate optional interface that the core checks with `instanceof`.

`SpiKind::Call` types are services an extension may call. Their compatibility follows the Application API rules.

### Operation stages

A plugin adds behaviour to an operation with a `StageDefinition`: a `Stage` for a named operation and phase,
anchored to a core stage. The compiler keeps the mandatory core order and rejects incompatible effects or phase
moves. `OperationContext` carries write-once facts such as `CompletedMessage`. Database work belongs in the Project
or Record phase; external I/O belongs in AfterCommit. See [Operation pipelines](/advanced/pipelines).

### Package boundaries

Dependencies point toward the core. A feature package uses the core's API and SPI, owns its own tables,
migrations and implementation types, never imports another package's `Internal` types and never writes to
another package's tables.

## Manifest

Each package records its classified surface in `packages/<package>/resources/contracts/php-api.json`
(format `chatom.php-api/1`): for every type its FQCN, kind, layer, `since` and, for SPI, the kind; then
modifiers, parents, public properties, method signatures with parameter names, order, types and defaults, and
enum cases. Internal types are excluded. The manifest also records platform metadata: package identity,
provider, config, routes, commands, publish tags and middleware.

```bash
php scripts/generate-api-manifest.php            # regenerate after a public change
php scripts/generate-api-manifest.php --check    # CI: the committed manifest is current
php scripts/generate-api-reference.php           # regenerate the reference pages
php scripts/generate-api-reference.php --check   # verify generated pages without rewriting
composer test:api-manifest
composer test:api-classification
```

Generation is deterministic and is compared across two independent builds.
The package/npm inventory input is `tests/Consumers/Docs/api-reference-inputs.json`;
PHP signatures come from the package-owned manifests. Update package ownership in that input
when the installable inventory changes, preserving the approved PHP members and TypeScript symbols.

## Strict classification

`tests/Arch/ApiClassificationTest.php` requires zero violations. It rejects an unclassified production type, a
type with two layers, a non-final Application API class, a public signature that leaks an internal or
unclassified type, and a reference to another package's `Internal` namespace. Negative fixtures prove each rule;
there is no general violation baseline.

### Retained SPI constructors

P3.10 preserves four public constructors already recorded in core's `php-api.json`. Making them private would
break the published PHP contract; promoting their dependencies to API/SPI would expose implementation details.
Their visibility, parameter names, order, native types and defaults remain unchanged, as do the manifest and
container lifetimes. Extensions should resolve these SPI Call services from the container and call their methods.

| Service | Retained internal constructor dependencies |
| --- | --- |
| `Chatom\Audit\AuditIntents` | `Chatom\Audit\Internal\AuditSettings`, `Chatom\Plugins\Internal\PluginContributions` |
| `Chatom\Outbox\DeliveryWriter` | `Chatom\Plugins\Internal\PluginContributions` |
| `Chatom\Search\SearchProjectionSource` | `Chatom\Messages\Internal\Reads\ReadStorage` |
| `Chatom\Search\SearchProjectionWriter` | `Chatom\Search\Internal\SearchProjectionSettings`, `Chatom\Plugins\Internal\PluginContributions`, `Chatom\Search\Internal\SearchProjectionPrivacy` |

`tests/Fixtures/Api/retained-spi-constructors.json` records these exact signatures, seven dependency edges and
their compatibility reasons. R5 permits only those constructor edges while the declaring type remains a final,
readonly SPI Call class since 1.0. A missing constructor or a change to its signature, classification or complete
internal dependency set invalidates its record (R7), leaving its R5 violations visible. Public methods,
properties, PHPDoc dependencies outside that set, other constructors and cross-package imports retain the
normal rules. This record does not make any dependency public or permit feature packages to import it.

## What the manifest does not catch

A manifest detects a change of shape, not its severity or a change of behaviour. Authorization, transaction
order, side effects, delivery guarantees and error responses are covered by behaviour tests; the
[SemVer policy](/reference/semver-policy#behavioural-changes-the-snapshot-cant-catch) lists them. Wire schemas,
config and migrations have their own checks.
