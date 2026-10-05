# P10.6 Completion Notes

Wire versioning policy, CE/ActorRef/problem documentation, webhooks/broadcasting and playground mocks reconciled against accepted D19/D24. Full changed product: ../P10.6-validation-tools/product-paths.json (37 files). Three new files: wire-versioning.md, mockWire.ts, mock.test.ts; no deleted files. Generated PHP API/reference and golden fixtures now include accepted senderKind projection. Exception masking follows Laravel host debug policy. Dual-publish is documented as an obligation for the first future v2 and is not implemented here.

Mandatory final candidate: `fd6c9dff7e31dfa16eb2ebf5aa309f618967ddf1e0593b4b7f2d78630b1668c0`. Final full receipt: `/home/vostrikov/projects/packages/chatom/plans/2026.09.27-№1-CHATOM-RC1/artifacts/P10.6-validation/fd6c9dff7e31dfa16eb2ebf5aa309f618967ddf1e0593b4b7f2d78630b1668c0/p10.6-full-final-006/receipt.json`. All six nodes GREEN, complete=true, candidate_fresh=true. PHP 2305 passed, 37 skipped, 7841 assertions. Golden 84 passed, 1 skipped, 1328 assertions (included in PHP totals). JS 338 passed. Docs claims: 311 fences, 15 claims. Pint, PHPStan, Rector and contract checks passed. Final docs build and scoped diff check passed on the same candidate in docs-final-007. Earlier supporting build/lint/typechecks have byte-verified unchanged inputs in supporting-input-freshness.json. Each attempt retains separate candidate-bound receipts and logs; earlier RED/incomplete attempts are historical, not acceptance evidence. Generation finished before final lint/checks.

Isolated SQLite :memory:, PHP 8.4.26, Node 24.12.0, pnpm 12.6.0. 28 PostgreSQL/MySQL catalogue checks and nine PostgreSQL-specific checks skipped. No server-database coverage claimed. Composer process timeout disabled for the completed full suite.

## Reconciliation

Exact declared command:

```sh
grep -rnE "\"event_id\"|'event_id'|X-Chatom-|\"actor_id\"|occurred_at|ChatomErrorBody|application/json\b.*error" packages docs examples apps tests --include=*.php --include=*.ts --include=*.vue --include=*.tsx --include=*.md --include=*.json | grep -v "UPGRADING.md\|CHANGELOG.md\|/vendor/\|node_modules"
```

Acceptance one-liner: `python3 plans/2026.09.27-№1-CHATOM-RC1/artifacts/P10.6-validation-tools/reconciliation.py` → 262 individually justified matches, 0 unexplained, 0 stale. The complete exact-line/multiplicity exception inventory in ../P10.6-validation-tools/allowlist.json is part of these Completion Notes. Each entry has a factual reason: persisted actor/event/audit fields, custom host authentication, negative compatibility/schema tests, defensive input stripping, or a REST JSON media-type regex false positive. No blanket directory exemption. The scan includes generated dist files.

## Review withdrawal and freshness

Owner instructed «продолжай, заканчивай без ревью» and reiterated «заканчивай без ревью». Original Grok selection preserved in owner-review/request.withdrawn.json. Review started on verified grok-4.7/high/500000 in fresh session 01a10aad-f310-7f23-bad5-09b7d4532d26, then was interrupted; no completed verdict exists. No independent GREEN is claimed or required after explicit owner withdrawal. Evidence: review-withdrawal.json.

qualification.json verifies live candidate/source bytes, dependency hashes, actual admitted run route and all mandatory validation. pre_mutation=allow; pre_final=allow. Closure follows the admitted run/attempt, scoped plan lint and reducer-derived scope-complete continuity.

## Separate findings and runtime

Extension-node/attachment recovery projection limitation is recorded in out-of-scope-findings.md for later work. Public regressions use watch() plus loadFirstPage(); extension hydration is not claimed. P10.7 was not executed.

Canonical Task source 0.28.2 needed an unpublished owning-source file-manifest traversal repair to avoid pnpm symlink cycles. Its 70 focused regression tests passed. runtime-witness.json binds the source fix. No SKM release/cache edit/commit, push or tag. Owner baseline .agents/.claude/.gitignore/CLAUDE edits excluded from the scoped Chatom commit.
