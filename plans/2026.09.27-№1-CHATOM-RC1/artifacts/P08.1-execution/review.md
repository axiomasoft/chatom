# P08.1 — Independent review

**Reviewer:** `claude-code/claude-opus-5-5` — subagent `chatom-reviewer`, fresh context, no access to the executor's reasoning
(plan.md §2 «Review `full`»: executor on opus → `chatom-reviewer` on opus in a clean context; `codex/gpt-6.1-sol` from the
execution sheet is a recommended pool model, not available in this session). Input: item spec, D06, diff, validation.md.

## Round 1 — `findings:1`

| # | Severity | Finding | Resolution |
|:--|:--|:--|:--|
| 1 | major | Plugin graph cache key covered only chatom package versions: a third-party/app plugin changed without `chatom:optimize` served a stale graph and definitions | Fixed: `DefinitionsCache::graphKey()` hashes each plugin class file + every installed Composer package version + legacy declarations + disabled ids; negative test in `PluginGraphCompilerTest` |
| 2 | minor | Any Authorize stage (foreign or conditional) satisfied the plugin-operation rule | Fixed: unconditional Authorize stage of the operation's own plugin; tests in `PluginOperationTest` |
| 3 | minor | Stage aimed at an operation of a disabled optional plugin fails compile | Open → P08.4 (forum operations) |
| 4 | minor | Namespace exception accepted `#[Spi]` classes of other first-party packages | Fixed: core-package `#[Spi]` only (`isCoreSpi`), test added |
| 5 | minor | Routes: POSIX-only absolute check; no route namespace / name-collision check | Fixed Windows paths; namespace and name collision → open (P08.3 routes move) |
| 6 | minor | Plugin driver could silently shadow a core built-in driver name | Fixed: built-in names reserved (`PLUGIN_DUPLICATE_CONTRIBUTION driver push:null (core, …)`) |
| 7 | minor | `PluginRegistrar` constructor / `$plugin` / `declarations()` on the SPI surface | Open → P08.8 (SPI proof with acme-badge) |
| 8 | minor | Legacy pseudo-plugin id collision overwrote a node | Fixed: `PLUGIN_DUPLICATE_ID`, test added |
| 9 | minor | Schema components built from sections without plugin contributions | Fixed: contributions merged before component materialization |
| 10 | minor | `CapabilityAbsentException::$capability` widened (`Capability\|string`, §Ex-3) | CHANGELOG note |
| 11 | minor/test | Cache test never boots a fresh app from the cached config; config comment inaccurate | Comment fixed; fresh-app boot → open (P08.8 consumer proof) |

## Round 2 — `GREEN`

All fixes verified, no new blocker/major. New minors (open): graph key hashes only the plugin class file (path repositories:
other edited files need `chatom:optimize`, documented); `Plugins\Internal` reads `ConfigurationCompiler::DRIVER_FALLBACKS`.

review: claude-code/claude-opus-5-5 GREEN
