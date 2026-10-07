# P12.8 validation

Implemented on base `dafe638b0a8a1b560c5f8c89ac222074fefedb2f`. Exact owning source, tests and configuration bytes are recorded in `source-fingerprint.json` (`bb1eadc63888f28be1852eaf06692ed74bee8325fd115a8e917acd92b44251e7`); changed paths are in `source-files.json`. Installed tool versions are in `versions.txt`.

Core engine modules now pass PHPStan max + strict rules + bleedingEdge without source ignores or baselines. The original report had 412 diagnostics (`strict-before.json`); final V1 reports zero. Typed plugin declarations, recorded/introspected schema shapes, configuration fallback generics, scalar/record readers and checked interface bindings retain the owning boundaries. HasChatomSpace keeps its absent/empty/declared-property fallback; the old configuration suppression is removed. SpaceTransactions::run retains its callback-preserving template. JSON action values have scalar/array/null PHPDoc boundaries; nested action shapes remain each handler's responsibility.

| Check | Result | Evidence |
| --- | --- | --- |
| V1 | exit 0: all thirteen engine directories plus real trait users in Channels/Models and forum/Internal/Models | V1.json, V1.log |
| V2 | exit 0: 243 passed, 743 assertions; one existing PostgreSQL-only skip | V2.json, V2.log |
| V3 core | exit 0: isolated package suite, 508 passed, 1713 assertions; 27 database-dependent skips; dependency gate passed | V3.json, V3.log |
| V3 security | exit 0: 1210 passed, 2077 assertions | V3.json, V3.log |
| V4 | exit 0: source/test Pint and 5 API manifest/classification tests, 25 assertions | V4.json, V4.log |
| Root analysis | composer analyse exit 0 under the current project profile | analyse-final.log |
| Affected Rector | exit 0, no proposed source changes | rector.json, rector-command.json |
| Final affected follow-up | exit 0: 100 passed, 237 assertions; pipeline aggregation, schema/scalar fallbacks, JSON request boundary, real extension round trip | final-affected.log, final-affected-command.json |

Successful unchanged evidence was retained. The final follow-up covers the late scalar fallback and invalid-stage assembly corrections without rerunning the unchanged full security matrix. Repaired first/second attempts are preserved; no stale manifest was regenerated to hide a failure. Native Api/Spi signatures, manifests, wire formats, schema and package dependencies are unchanged.

## Corrections and controls

- Invalid `auth.providers.users.model` fallbacks previously entered ActorSettings despite its model contract. ActorsSection now records a configuration problem before definitions can be used; CoreSectionsTest covers a missing class and stdClass.
- HasChatomKey returned an explicit enum connection directly through a native ?string return, causing a TypeError. It now delegates normalization to Eloquent; HasChatomSpaceTest covers a string-backed enum and absent/empty/declared model properties.
- The action request's opaque mixed value could include a non-JSON object. ExtensionActionRequest now rejects it with the existing Laravel validation exception; tests preserve null, false, zero, string zero and nested arrays. No native public signature changed.
- Malformed cache envelopes are refused before hydration; DefinitionsCache still catches decode failures and recompiles. Interface-bound container substitutions are preserved, including a replacement AgentHandler/TriggerPolicy of another concrete class.
- Configured model query/on/destroy/static entry points preserve concrete model resolution, collections, positional IDs and named static arguments. A consumer override without a native destroy() return type proves the inherited SPI remains compatible.
- Missing core handlers remain aggregated InvalidPipelineException problems, rather than introducing a low-level assembly error. Schema recordings keep unknown modifiers visible and retain the existing unverified/repair-refusal semantics.

## Verification adjustments and limits

- V1 originally listed traits while omitting all of their concrete users, producing trait.unused and leaving trait bodies unchecked. Existing consumer source was added to analysis; no companion source was modified and no trait rule was disabled.
- V2/V4 include the new boundary/consumer tests. Direct V4 reproduces the stale local Testbench skeleton already recorded in P12.6. The existing clean-testbench launcher is used with AUTH_MODEL=Illuminate\Foundation\Auth\User, an actual model for that isolated skeleton. Both manifestations of the environment failure are retained in V4-first/second logs.
- Rector's only original proposal was adding native destroy(): int to the public trait. That breaks untyped consumer overrides, so rector.php excludes that exact rule for that exact file under D29; all other rules remain active. The original proposal is in rector-first.json.
- Real PostgreSQL/MySQL catalog/concurrency branches were not newly qualified in this SQLite execution. Their explicit skips are retained. No timed benchmark experiments, independent reviewer, release, push or publishing action ran. Root max/strict convergence remains the authorized successor P12.9.
- The installed Task marketplace uses plan.py; the cached Codex adapter references an absent plan-work.py. Admission, validation registration and closure use the installed canonical command/runtime with observed codex/gpt-6.1-sol/high. Its commit facade permanently excludes tracked generated views even with explicit --path additions; one native scoped Git commit includes those item-owned generated outputs with the same Plan trailers.

Because this diff touches SPI traits and auth/JSON boundaries, a separate owner-requested task:review is recommended; none was started here.
