---
title: API snapshot & the frozen public surface
description: How chatom's public surface is captured in a golden reflection snapshot, regenerated deliberately, and gated so nothing freezes without a live call site and a test.
outline: [2, 3]
---

# API snapshot & the frozen public surface

::: info P02.4 implementation status (2026-09-23)
This repository now ships an executable snapshot gate. **Implemented categories today:**
`contracts`, `facade`, `exceptions`, `enums`, `packages`, `config`, `routes`, `commands`,
`publish_tags`, `middleware`. **Not yet machine-guarded** (still documented-only until a
follow-up adds extractors): `events`, `event_registry`, REST `envelope`, dedicated `errors`
registry rows, `migrations`, `stubs`, and the catch-all `misc` bucket. Shared JSON contract
fixtures live under `tests/Fixtures/Contracts/` with PHP (`WireNormalizer`) and TypeScript
(`normalizeWire`) parity tests reported separately from the snapshot compare gate.
:::

chatom's public contract — described in prose across [Public surface](/reference/public-surface) and [SemVer policy](/reference/semver-policy) — is additionally backed by an **executable snapshot test**: a reflection-based scan of the codebase that captures every public element in a deterministic, canonical form and compares it against a golden file checked into the repository. A behavioral or signature change to anything covered below fails CI with a readable diff, not a silent drift.

## What is captured

The snapshot covers nine categories of the public surface. Several SemVer classes from the [SemVer policy](/reference/semver-policy) share a single extraction mechanism, so one category can back more than one SemVer class.

| Category | What it captures | How it's captured |
| --- | --- | --- |
| PHP contract signatures | Every method of every `@api`-marked interface under `Chatom\Contracts\**` — full signature including parameter names | `ReflectionClass` / `ReflectionMethod` / `ReflectionParameter` |
| The facade | The root manager's public proxy methods, checked for parity against the `@method` docblock on the facade before being recorded | `ReflectionClass(Chatom::class)` plus a docblock parser; a parity mismatch fails generation outright |
| Events & the event registry | Every `Chatom\Events\**` class (implemented interfaces) plus the deterministic `EventRegistry` metadata — kind (domain / server projection / ephemeral), version, `data` shape, `ShouldDispatchAfterCommit`, `broadcastAs()` | `ReflectionClass` per event class, plus a walk of `EventRegistry::all()` |
| Config keys | Every leaf config key across the installed packages — path, type, default, env var name, space-overridability | A walk of the `Config` facade tree cross-checked against the shipped `config/*.php` defaults (a mismatch between the two is a generation error, not a silent pick) |
| REST routes | Every route's relative path (after the consumer's mount prefix), route name, HTTP method, success status — plus the response envelope and cursor shape as literal, hand-authored data | `Route::getRoutes()` filtered by the package's route-group middleware |
| Error codes & exceptions | The registry of machine-readable error codes and HTTP statuses, paired with every `Chatom\Exceptions\**` class (FQCN, parent) — checked for a strict 1:1 parity between code and exception | A walk of the declared code registry plus `ReflectionClass` per exception |
| Enum cases | Every `@api`-marked enum's backed values and its closed/extensible marker | `ReflectionEnum`; the closed/extensible marker is read from the [SemVer policy](/reference/semver-policy) table, not re-decided here |
| Publish tags, commands, migrations, stubs | Every `vendor:publish` tag, every artisan command's signature/options, every publishable migration filename, and every stub template (tracked by a normalized content hash of its class name and required-method signatures, not its formatting) | `ServiceProvider::pathsToPublish()`, `ReflectionClass` on each command, directory listings for migrations and stubs |
| Everything else | `@api`-marked methods on partially-public classes (services, and a small set of classes that are public in part), non-`defer` extension points, the middleware alias, DTO/VO shapes appearing in public signatures, the `chatom.models` / `chatom.table_names` map keys, package identity (`composer.json` name and provider registration), and the declared test surface | The same reflection mechanisms applied to additional registries |

Each category maps onto one or more SemVer classes from the [SemVer policy](/reference/semver-policy) §1 — that document is the authority on what counts as breaking for a given kind of change; the snapshot only detects that something changed and shows both sides of the diff.

::: tip Why nine categories, not eight
Eight of the categories map directly to the contract documents (`public-surface.md`, `events-wire.md`, `config-schema.md`, `rest-wire.md`). The ninth — "everything else" — exists because several SemVer classes (services, extension points, the middleware alias, DTO/VO shapes, model/table maps, package identity, the test surface) would otherwise have no machine-verified guard at all.
:::

## The golden file & regeneration

The captured surface lives in a single golden file: **`packages/<pkg>/resources/contracts/php-api.json`**, a plain PHP array (not a serialized object) with one top-level key per category — `contracts`, `facade`, `events`, `event_registry`, `config`, `routes`, `envelope`, `errors`, `exceptions`, `enums`, `publish_tags`, `commands`, `migrations`, `stubs`, `misc`. It sits at the test-suite root rather than inside any single package's `tests/` directory, because the surface it captures spans packages (routes and enums, for instance, come from both core and companion packages).

A single golden file, rather than one per category, keeps a PR that touches two related categories (a contract change alongside its event) reviewable in one diff instead of scattered across many files.

### Regenerating the snapshot

The golden file is a derived artifact, never hand-edited — the same discipline as `composer.lock`.

- **`CHATOM_UPDATE_API_MANIFEST=1`** — setting this environment variable switches the snapshot test from *compare* mode to *write* mode: it rebuilds every section and overwrites the golden file instead of diffing against it.
- **`php scripts/generate-api-manifest.php`** — the one documented entry point for regeneration; it wraps the run with the environment variable above.
- The regeneration script runs the generator **twice** in a row on the same tree and requires an empty diff between the two runs before accepting the result. A non-empty diff between two runs of the same tree indicates a non-deterministic generator (unstable sort, environment-dependent output), not a legitimate second answer, and the regeneration aborts.
- A regeneration that changes the golden file's content should be accompanied by a recorded decision (a plan/ADR entry) and, when the change is anything beyond a purely additive extension, an entry in `UPGRADING.md`.

::: warning CI never regenerates
CI always runs the snapshot test **without** the environment variable — comparison only. If CI ever set `CHATOM_UPDATE_API_MANIFEST`, it would silently rewrite the golden file to match whatever the code currently does on every run, which defeats the entire mechanism: the snapshot would stop catching anything because it would adapt to the code automatically.
:::

### Canonicalization rules

Two independent runs of the generator on the same tree must produce a byte-identical golden file. That determinism rests on explicit rules, not "sorted somehow":

- **Sections are sorted by their key, byte order (`strcmp`)** — FQCN for `contracts`/`events`/`exceptions`/`enums`, config-key path for `config`, route name for `routes`, error code for `errors`, tag/path for `publish_tags`/`stubs`.
- **Methods within a class are sorted by method name, byte order** — declaration order in the file is not itself part of the contract.
- **Parameters are printed in declaration order, never sorted** — parameter position is part of the signature; reordering two parameters is a breaking change, and sorting them would erase that signal.
- **Enum cases are printed in declaration order, not sorted** — case order isn't itself contractual, but declaration order keeps diffs human-readable.
- **Union types print in `ReflectionUnionType::getTypes()` order, with one exception: `null` is always printed last**, regardless of whether the parameter was declared `?Type` or `Type|null` (reflection returns the same nullable type for both forms). Example: `string|int` stays `string|int`; both `?string` and `string|null` print as `string|null`.
- **Defaults are printed as literals, never as expressions.** Scalars/arrays go through `var_export()` with whitespace normalized to one line; a backed-enum default prints as `EnumFqcn::CASE` (the case name, not `->value`). A method call or class constant used as a default is rejected outright — the generator fails rather than serialize something unreproducible.
- **A variadic parameter** prints as `...$name` with its element type and stays the last parameter for sorting/diff purposes (PHP's own syntax guarantees this).
- **`@internal`-marked elements are excluded before serialization**, not filtered afterward — the golden file never contains an internal element, even transiently.
- **Only the stable `ReflectionType` API is used** — nothing parses the string output of `Reflection*::__toString()`, which varies across PHP minor versions; the generator builds its canonical strings from structural reflection fields instead.

## The live-surface gate

An element of any category enters the golden file **only if it has both**:

1. a live call site in code outside its own declaration (a call, a dispatch, a route registration, a config read, and so on), **and**
2. a test referencing the element, or the behavior that passes through it.

An element missing either condition is not "kept by default" — the generator simply omits it from the snapshot. It may still be listed in a contract document's `defer` registry (see [SemVer policy](/reference/semver-policy) §6) with a deferred status, but it will not appear in the golden file until both conditions are demonstrably met. This is a general governance principle for the whole frozen surface, not a per-category exception: an interface method nobody calls, an event nobody dispatches, a config key nobody reads, an enum case nobody matches on — none of these are silently frozen just because they exist in source.

When the gate is violated, the snapshot test fails on the resulting mismatch: an element added without both conditions won't appear in the generated snapshot and will show as an unexpected removal against the committed golden file; an element that quietly loses its call site or test will show the same way in reverse.

## Diff semantics

The snapshot test always shows **both sides** of a mismatch — what the golden file has and what the current code produced — never just "mismatch detected". That's what lets a reviewer tell an additive change from a breaking one without opening the golden file by hand.

| Diff event | Example | Classification |
| --- | --- | --- |
| A key exists in the built snapshot but not in golden | New interface, new config key, new route | Additive |
| A key exists in golden but not in the built snapshot | Removed method, deleted route, dropped enum case | Breaking |
| A key exists in both, but its canonical string differs | Changed parameter type, changed HTTP status, changed backed value | Breaking or additive — decided by the matching [SemVer policy](/reference/semver-policy) row for that category, not by the snapshot itself |
| A nested map (`config`, `event_registry`, `errors`) gains a new field under an existing key | New `data` field on an event, new optional request parameter | Additive |

## What the snapshot does not catch

The snapshot verifies **shape**, not behavior, and it only guards what it has been told to guard:

- **Behavior.** A method whose signature is unchanged but whose implementation now returns something different produces a byte-identical snapshot — the snapshot and ordinary behavioral/feature tests are two independent gates, and neither substitutes for the other.
- **Order of side effects.** A reordering of pipeline steps with no signature change is invisible to the snapshot even where it is a breaking change per the [SemVer policy](/reference/semver-policy) — this is covered by separate deterministic-order tests and explicit `POSITION` constants in the extension-point registry.
- **Error message text.** The human-readable `message` on an error response is deliberately outside the contract and is never canonicalized — changing its wording is never a snapshot diff.
- **Completeness of coverage.** The snapshot only guards what is already enumerated in its categories today. A genuinely new class of public element (a future extension axis, for instance) won't appear in the golden file on its own and stays unguarded until it's added as an explicit category here — reviewing changes to this document is how a new category gets onto the radar.

## See also

- [Public surface](/reference/public-surface) — the contract this snapshot enforces.
- [SemVer policy](/reference/semver-policy) — the SemVer classification behind each frozen category.
- [REST API reference](/reference/rest-api) — the routes, error codes and envelope shapes captured by the snapshot.
- [Events & console commands](/reference/events-and-commands) — the events and commands captured by the snapshot.
- [Drivers reference](/reference/drivers) — driver contracts as part of the reflected PHP contract surface.
