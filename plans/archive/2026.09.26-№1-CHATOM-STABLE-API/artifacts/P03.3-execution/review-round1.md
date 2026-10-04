Independent product review of P03.3 (panel → space). Executor was Codex/gpt-6-sol/high. This is not a plan-design audit.

**No blockers.** Mechanical rename, UI exception table, D40 acceptance corrections, and recorded validation line up. Demonstrated impact for a defect was not found.

**Focus checks**

- **UI/prose:** All 16 `term-exceptions-p03.tsv` rows are applied (Window / Widget / Card / Pane / View State / Console). Added-line corruption patterns (`widget space`, `thread space`, `spaceRef`, `space heading`, `demo space`, `forum-demo__space`) are absent. D40 comment rewords are in place (`demo registry entry`, `registered demo definition`).
- **Named arguments / declarations:** Product PHP/TS have `space:` / `?string $space` / `Space $space`; no leftover `$panel`, `panel:`, `ChatPanelProvider`, `registerPanel`. Facade is `space()` / `spaces()` / `registerSpace()`.
- **Schema/wire:** DB/wire discriminator is `space` (not `space_id`). Event envelope PHP, JSON Schema, golden events, and TS realtime payloads agree. REST resources still omit the internal column. OpenAPI still has no `space`/`panel` query parameter; that gap predates this item (no `panel` to rename).
- **CSS:** `--chatom-space-*` is gone; `--chatom-spacing-*` is used; `white-space` is intact; widget chrome is `chatom-window*`.
- **Golden map:** 16 entries (`keys.panel`, 13 `values.*` including SQL index names and constraint column lists, `columns.panel` + `columns.panel_id` → `space`). `check-map` is green; one apply-map from original input reproduces 100 fixture JSON bytes; PG schema lists are identifier-ordered; `GoldenRenameMapTest` has 16 assertions (unapplied/dead/CI/collision/cumulative/SQL/`indexdef`/order).
- **Residue gate:** Predecessor patterns are translated with the Golden key map (`panel`/`Panel`/`PANEL`) while keeping full regex identity, `max`, and owners. Negative controls reject higher limits and broader patterns. `ConfigurationDiagnostics` line 87 matches the translated inventory pattern.

**Validation (as recorded in `var/p033`)**

`check-complete.log`: Pint 972, PHPStan OK, Rector OK, 608 passed / 4 skipped. `packages-final.log` green. `pg-golden-final.log`: 83 passed on isolated PostgreSQL 17. Golden map/proof/sensitivity, JS typecheck/test/build/lint, snapshot delta, client snapshot order (118 lines), docs claim ± negative, phase-base baseline GREEN. Default-main baseline RED retained per D38/D39/D40.

**Evidence inspected:** P03.3 spec, `term-exceptions-p03.tsv`, D40 + `owner-authorization.md`; listed `var/p033` logs; product trees (`packages/`, `apps/`, `docs/`, `examples/`, `tests/` except allowed CHANGELOG / `rename-map.json` source keys); golden harness (`golden.php`, `GoldenWorld.php:100`, `SchemaGoldenTest.php:11`); residue inventory + `CoreCompanionResidueTest.php`; OpenAPI/JSON Schema/TS/PHP envelope.

review: cursor/grok-4.6 GREEN
