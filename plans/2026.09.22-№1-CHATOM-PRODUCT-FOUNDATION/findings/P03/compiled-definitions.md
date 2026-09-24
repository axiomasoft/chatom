# P03.1 compiled definitions receipt

**Item:** P03.1
**Date:** 2026-09-23
**Affirms:** D05, D06

## Snapshot

`ConfigurationCompiler::compile(array $config): RuntimeDefinitions` is the single compile path.
`ChatomServiceProvider` binds `RuntimeDefinitions` as a singleton, then Panel / channel-type /
extension registries read from that snapshot. Boot force-resolves the snapshot after every
package `register()` has merged config (forum/poll/voice FQCN pushes included).

`Panel` remains a public mutable builder (compiler input). The snapshot stores frozen clones
from `Panel::materialize()`; table/model/id-strategy getters on those clones do not read live
`config()`. Mutating a retained builder or `config()` after compile does not change the frozen
copy. A new generation is a new compile (new digest).

## Core keys vs extension namespaces

Closed top-level keys: `ConfigurationCompiler::CORE_KEYS` (the keys of `config/chatom.php`).
An unknown top-level key without `.` fails closed. A namespaced key (`vendor.capability`) is
accepted and ignored by the core compiler.

## Storage classification (D06)

Fingerprint = resolved `channels` + `members` + `messages` table names. Two non-alias panels
with the same fingerprint raise `SharedStorageException`. `Panel::aliasOf($id)` names an
explicit shared boundary. SQL identifiers: `^[a-zA-Z_][a-zA-Z0-9_]*$`, length ≤ 63.

## Cacheability

Compilation is array-in / snapshot-out. No DB or network. JSON-round-tripped config (the
`config:cache` shape) yields the same digest as the uncached array. Cached/uncached container
boots share the digest after `forgetInstance`.

## REG-CH-006

Promoted to green: compile of default + prefix-less second panel throws `SharedStorageException`.
Physical named-connection isolation remains P03.3.

## Lifecycle APIs used

| API | Use |
|:--|:--|
| `ServiceProvider::mergeConfigFrom` | package defaults |
| `config()` / `Repository::set` in companion `register()` | FQCN / array pushes before compile |
| `Application::singleton` + lazy closures | one snapshot per process |
| `Application::make(RuntimeDefinitions::class)` in `boot()` | fail before the first command |
| `php artisan config:cache` (documented, not executed in-process) | no closures; same digest on JSON round-trip |
