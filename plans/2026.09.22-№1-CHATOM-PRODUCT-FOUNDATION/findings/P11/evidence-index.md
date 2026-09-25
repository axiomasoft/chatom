# P11 evidence index

Current worktree verification, 2026-09-25. Compatibility mode remains `migration/deprecation`. Packed Composer/npm receipts are release proof. Path repositories, npm workspaces and VitePress HTML are not.

| Carrier | Result | Direct evidence and boundary |
|:--|:--|:--|
| P11.1 claim gate | green | `scripts/docs-claim-gate.php`, `tests/Consumers/Docs/DocsClaimGateTest.php`, `claim-manifest.json` |
| P11.2 Laravel comments | green | `tests/Consumers/Laravel/receipts/laravel-comments-php84-l13-sqlite.json`; UX01/UX03/UX05. Live zip digest ≠ committed P09 cell (`p09_core_match: false`) |
| P11.3 npm pack client+forum | green | `tests/Consumers/TypeScript/receipts/typescript-forum-npm-pack.json`; UX02/UX03/UX04. `./vue` subpath is not the UX04 packed proof |
| P11.4 generated exports | green | `scripts/generate-api-reference.php`; `docs/reference/generated/public-exports.json`; `GeneratedApiReferenceTest` |
| P11.4 cookbooks | green as cookbooks | diagnosis/recovery/retry/privacy/upgrade pages link P10/P06/P09/P11.2–P11.3 evidence; they do not rerun packed suites |
| P11.4 governance | green | `tests/Consumers/Docs/governance-inventory.json`; MIT LICENSE; no invented SLA or CLA |
| UX01–UX07 | mapped | P11.2, P11.3, or named P06/P09/P10 evidence plus P11.4 cookbooks for UX06/UX07 |

## RED (not relabelled)

| ID | Disposition |
|:--|:--|
| `DOC-CORE-MIGRATION-TABLES` | Current install prose lists engine tables only. Packed P09 engine zip/cell may still ship attachments/outbox/webhook migrations until P09.2 extraction is committed and cells rerun |
| `DOC-RELAY-CORE-OPERATOR` | Webhooks page is **historical**. `chatom:relay` is `axioma-studio/chatom-delivery`. Packed identity remains P09 |

## Must not infer

| ID | Boundary |
|:--|:--|
| HTML-NOT-PACKED | VitePress build is freshness, not a consumer receipt |
| WORKSPACE-NOT-RELEASE | `file:` / path / `npm link` is not P11.2/P11.3 |
| DOCTOR-NOT-IN-P09-ZIP | P11.2 engine zip lacked `chatom:doctor`; P10 snapshot still has the command |
| DIGEST-NOT-CELL | Live comments zip `b6373658…` ≠ P09 cell `e9ec16c5…` |
| JSON-NOT-JSONB | `$table->json()` is PostgreSQL `json` (CH-208 / N09) |
| PUBLISH-NOT-DONE | Local archives are not Packagist/npm publication (P12) |

## Obligation disposition

| IDs | Disposition |
|:--|:--|
| UX01–UX05 | Packed consumers P11.2/P11.3 |
| UX06 | Cookbook → P06/P10 doctor/repair/redrive/restore |
| UX07 | Cookbook → P09 upgrade matrix + naming retain |
| CH-201 | [Glossary](../../../../docs/guide/glossary.md) |
| CH-208 / N09 | Installation + glossary: `json`, not `jsonb` |
| CH-307 | ADR-0003/0004 linked from glossary; historical comment sweep not a second product rewrite |
| CH-308 | Repository LICENSE/SECURITY/CONTRIBUTING/SUPPORT/UPGRADING/CoC + omission reasons |
| N06 | Release-truth gate + generated exports from P07 inventory |

Rerun `composer test:docs-claims` and `tests/Consumers/Docs` when docs claims, public snapshots, or export maps change. Do not rerun P11.2/P11.3 packed apps for bookkeeping-only docs classification. Invalidate packed receipts when artifact bytes change.
