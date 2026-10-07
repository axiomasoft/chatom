# P12.7 validation — 2026-10-07

Base revision and exact source/test/tooling hashes are recorded in
`source-fingerprint.json`; owning changes are listed in `change-map.json`.
Direct tools use PHP 8.4.26. Installed versions are in `tool-versions.json`.

## Result

All 171 forum source files pass PHPStan max, strict/deprecation rules,
bleedingEdge and uninitialized-property checking. The initial current-tree
report contained 281 diagnostics, compared with 113 in the design's max-only
inventory. No baseline, ignore, rule disable or source exclusion was added.

Native public signatures, package manifests, dependency constraints, schema
and wire snapshots are unchanged. ForumSpaceProvider remains extensible.
Connection selection, transaction/lock ordering, authorization and projection
boundaries retain their existing paths.

## Acceptance and affected checks

Every command below exited 0 unless explicitly stated otherwise. Tests used
`APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory:`; the package and
root harnesses use their existing test-database guards and process-owned schema
directories. No persistent or external database was mutated.

| Check | Actual command and outcome | Evidence |
| --- | --- | --- |
| V1 | `php8.4 vendor/bin/phpstan analyse -c phpstan.strict.neon --no-progress --memory-limit=2G packages/forum/src`: zero errors across the complete source tree. | `V1-final.log`, `phpstan-before.json` |
| V2 | `bash scripts/test-quality-packages.sh --packages=forum`: 265 passed, 1386 assertions; dependency check passed. Two backend-specific tests skipped. | `V2-forum.log` |
| V2 affected refresh | `php8.4 packages/forum/vendor/bin/pest --configuration=packages/forum/phpunit.xml packages/forum/tests/Feature/ForumOperationsTest.php`: 14 passed, 86 assertions, including the final null-space refusal regression. | `V2-forum-operations-final.log` |
| V2 provider refresh | From `packages/forum`, `php8.4 vendor/bin/pest tests/Feature/ForumProviderBootTest.php`: 7 passed, 28 assertions, including malformed compiled-settings inputs. | `forum-provider-final.log` |
| V3 style | `php8.4 vendor/bin/pint --test packages/forum/src`: passed. Additional affected source and new/changed test formatting also passed. | `V3-style.log`, `style-affected-final.log` |
| V3 public contracts | `php8.4 scripts/with-clean-testbench.php vendor/bin/pest tests/Arch/ApiManifestTest.php tests/Arch/ApiClassificationTest.php`: 5 passed, 25 assertions; existing snapshots match byte for byte. | `V3-api-clean.log` |
| V4 | `composer test:contract-fixtures`: 3 passed, 12 assertions, including its existing negative control. | `V4-contract-fixtures.log` |
| Search | `php8.4 vendor/bin/pest tests/Integration/Forum/ForumSearchTest.php`: 22 passed, 130 assertions; filtering, projection, cursor and literal LIKE escaping retained. | `forum-search.log` |
| Tool controls | `php8.4 vendor/bin/pest tests/Unit/Quality/LarastanInstanceMethodsTest.php`: positive forwarding fixture passes; negative fixture retains exactly static-call, argument, missing-method and model-return errors. | `larastan-controls-final.log` |
| Tool delivery | `composer install --no-interaction --no-progress`: applies the source patch from clean installed bytes; an already patched install also succeeds. Dependencies remain locked. | `composer-delivery-fresh.log`, `composer-delivery.log` |
| Rector, supplemental | `php8.4 vendor/bin/rector process --dry-run packages/forum/src`: **exit 2**, 39 files proposed. An original-HEAD scratch source run also exits 2 and proposes the same 39 paths. This existing convergence work belongs to P12.2; no Rector edits were applied here. | `rector-forum.log`, `rector-before.log`, `rector-reconciliation.json` |

## Defect and boundary inventory

- Larastan 3.12.2 marks instance-forwarded Eloquent methods static. After product
  fixes this accounted for 104 false strict-call diagnostics. The tracked patch
  modifies the owning Larastan source, delivered by root Composer install/update
  hooks. Instance forwarding gets nonstatic reflection; static model forwarding
  gets its own static reflection. Native methods and macros retain their original
  reflection. Parameters, model generics and return checks remain enabled. The
  patch is tooling only; its maintenance and controls are documented in
  `tools/quality/patches/README.md`.
- Forum model ID annotations now admit real bigint driver values. Explicit
  string serialization of IDs and nullable pointers is preserved. Resource tests
  pin bigint IDs, zero, null parents, false flags and sparse viewer state.
- `StoredValue` checks actual mixed driver/request values before existing scalar
  coercion. Null, false, zero, numeric strings and Stringable identities retain
  their previous result. Compound values are explicitly refused instead of
  becoming accidental array/object identifiers; negative tests pin this malformed
  input correction. Typed model IDs keep their original int/string identity.
- Schema construction checks the public `SettingsLookup` contract before reading
  compiled settings. Package boot covers valid settings and provider tests cover
  absent/untyped lookups. Topic subscriptions retain TypeError for a null topic
  space; they never silently authorize against the default space.
- Bound SQL values, pagination keys, query scopes and connections are retained.
  Scalar aggregate reads use the query builder so selected aliases are not
  misrepresented as model properties. Raw aggregate/LIKE expressions use constant
  SQL; `score` and `body_text` belong only to their respective owning joined
  tables in the existing schema. Forum flag channel filtering uses the same
  underlying query with a bound value. Open flag IDs are a sequential list.
- Core cursor adapters consume only pagination coordinates from the source;
  their source-item PHPDoc uses an existential generic instead of invariant
  `mixed`. This permits the existing forum model page without changing any native
  signature or replacing page contents. Forum post tests cover the adapter.

## Failures and limits retained

The direct V3 manifest check reproduced the stale local Testbench skeleton
configuration issue already documented in P12.1/P12.6 (`V3-api.log`, exit 1).
The existing clean launcher passes; no snapshot was regenerated to conceal it.
The first analyzer-control fixture had an unnecessary nullable wrong return and
also reported `return.unusedType`; removing that fixture-only nullability yields
the intended four negative diagnostics.

`ForumNamedPostgresTest` and `MySqlParentGuardTest` are the two SQLite skips.
No connectionName resolution path changed, so the conditional named-Postgres
run is not triggered. These results do not claim fresh PostgreSQL lock-contention
or MySQL trigger proof. Supplemental Rector remains red as recorded above.

The plugin cache referenced an unavailable `plan-work.py` facade; the installed
marketplace's current task command uses `plan.py`. Admission, context, logging
and closure use that installed facade with the observed
`codex/gpt-6.1-sol/high` session route. Scope is P12.7; no independent review,
remote publication, push or tag was performed.

External primary-source refresh responses are preserved verbatim in
`research-refresh.json`. Repository facts and installed source, rather than
web search results, determine the correction and final acceptance.
