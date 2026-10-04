# P03 design dry runs (2026-09-26, commit `18fdea8`, pre-P02 checkout)

Scratch worktrees under the session scratchpad; host PHP 8.3.33 + `composer install` (HEAD still
allows `^8.3`); SQLite; `vendor/bin/pest --compact` (sequential). Evidence, not execution: nothing
was committed. P02 has not run on this checkout, so every number here is a **reference** for the
executor, who compares shapes (classes of failures), not exact counts.

## Baseline (pristine worktree)

`Tests: 1 failed, 36 skipped, 1726 passed (6848 assertions)` — the one failure is the known
`Tests\Consumers\P12\CandidateManifestTest` (retired by P02.1, D-P02-06).

## Dry run A — term renames, php + docs channels (P03.3 + P03.4 rules)

Rules: `S01,S02,A01,A02,A03,M01,O01,X01,X02` (X02 scope pointed at pre-P03.1 paths for the run).

| Step | Result |
|:--|:--|
| `rename-terms.php apply --channel=php` | 525 files changed |
| `rename-terms.php paths --channel=php` | 77 files moved (all `*Panel*`-named PHP/stub/test files) |
| `rename-terms.php verify --channel=php` | exit 0 |
| `collide-scope.php` (scope-level) | 0 collisions (negative control: an injected `$chatable`+`$actor` function and `panelId()`+`spaceId()` class → 2 collisions, exit 1) |
| `composer test:api-snapshot:update` + `composer generate:api-reference` | regenerated |
| full suite | `2 failed, 36 skipped, 1725 passed` — P12 (known) + `DocsClaimGateTest` (docs channel not yet applied) |
| `apply/paths --channel=docs` | 50 files changed, `docs/concepts/panels.md → spaces.md` |
| docs tests after docs channel | remaining: `packed P12 … different candidate bytes` (retired by P02.1) and `finding omits claim EXT-ACTOR[-SNIPPET]` → `chatomDocsCheckFinding` reads the **archived PLAN1** finding (fix: D-P03-08, P03.4) |

Found and fixed during the run (tool is final in `scripts/`):
1. `X01` as a literal also renamed the route name `chatom.extensions.actions` (RouteNotFound ×53,
   OpenAPI operationId drift). Fixed: `match=regex`, `chatom\.extensions(?!\.actions)`.

## Dry run B — module relayout of core (P03.1), 317 rows whose FQCN P02 does not touch

| Step | Result |
|:--|:--|
| `relayout.php imports` | 54 files got explicit `use` for siblings that scatter to other modules |
| `relayout.php rector` + Rector 2.x | 297 renames, 609 files changed |
| `relayout.php relocate` | 289 `git mv` + 8 bridge `git rm` |
| `relayout.php strings` | 650 files (FQCN strings, docs, snapshots, `phpstan.neon`, claim fixtures) |
| `relayout.php verify` | exit 0 |
| full suite before gate updates | `51 failed` — classes F1–F6 below |
| full suite after the prescribed gate/test updates | `5 failed, 36 skipped, 1722 passed`: P12 ×2 (known), D21 layout gate listing pre-P02 residue (attachments/webhooks files that P02 moves out — absent on a real post-P02 tree), a flaky voice-probe callback in `EnumsTest` (random order; not reproduced on rerun of the file), and the scratch edit of `MakePanelCommandTest` that was not fully applied (the prescribed edit is in `examples.md §P03.1-make-panel-test`) |

Failure classes (all have a prescribed step in `research/P03-design.md §4 P03.1`):
- **F1 depth-relative paths** — `__DIR__."/../../../stubs/…"` (double-quoted) and `dirname(__DIR__, 3)`
  were not rewritten by the P02 fixer. Fixed in `relayout.php relocate` (depth delta for both forms).
- **F2 source-file paths in text** — `tests/Consumers/Docs/claim-manifest.json` `fixture` paths and
  `phpstan.neon` paths. Fixed in `relayout.php strings` (old path → new path for every moved type).
- **F3 snapshot scope** — `PublicApiSnapshot` scanned only `src/{Contracts,Exceptions,Enums}`; after
  D21 those live in `src/<Module>/{…}`. Prescribed `moduleRoots()`; expected snapshot delta = exactly
  8 types becoming visible (`research/P03-design.md §3.3`).
- **F4 obsolete layout tests** — `ArchitectureGatesTest` "D24 public reaction FQCNs…" and "the pilot
  moved only Reactions…" assert the bridges; replaced by the D21 layout gate (+ negative control).
- **F5 L3 prefix allowlists** — replaced by the `\Internal\` segment rule.
- **F6 consumer example allowlist** — `ExampleSurfaceTest` allow/forbid prefix lists replaced by the
  `\Internal\` rule; examples' imports are an exposure source of the module map.
- **F7 interpolated FQCN** — `tests/Feature/MakePanelCommandTest.php` builds `use Chatom\\Models\\{$import}`
  (also noted by P02 facts). Prescribed dataset edit.

Tool defects found (fixed in both P03 and P02 tools):
- `git grep -F` on git 2.43 silently returns no match for needles containing `\E` (for example
  `Chatom\Enums\…`: PCRE `\Q…\E` quoting), so a `verify` built on it reports false "clean".
  `relayout.php verify` and `artifacts/P02-design/scripts/move-classes.php verify` now scan in PHP.
- Bridge files modified by Rector cannot be `git rm`-ed without `-f`.
- Hard-linked `vendor/` copies between worktrees corrupt autoload (Pest `DatasetMissing`): each
  worktree needs its own `composer install`.

## Dry run C — js channel (S02 + C01) on `clients/` with the exception table mapped to pre-P02 paths

49 files changed; `verify --channel=js` exit 0; no UI-meaning line turned into "space"
(`grep` for `widget space|thread space|spaceRef|demo space|forum-demo__space` empty). Playwright
variable renamed to `widget` (not `window`, which would shadow the DOM global).
TypeScript typecheck/tests were **not** run (no Node toolchain in the design scratch) —
`VERIFY-AT-EXEC` in P03.3.
