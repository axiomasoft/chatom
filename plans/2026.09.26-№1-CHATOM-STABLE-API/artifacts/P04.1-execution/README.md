# P04.1 execution

Implements the API/SPI classification mechanism in report mode with a shrink-only baseline, nine generated per-package php-api.json manifests and platform ownership. Retires the four old PHP snapshot files and migrates docs claims, example import checks, CI and sensitivity to the new carriers. Product types remain unmarked in this item.

## Reconciliation

`../P04/reconciliation.json` preserves the raw design crosscheck and normalizes only the four accepted P03 vocabulary substitutions from `artifacts/P03/rename-rules.csv`: ChatomDocument → MessageDocument, ExtensionPayload → MessageNodePayload, AttachExtensions → PersistExtensionNodeState, DefaultChatSpace → DefaultSpaceProvider. Original crosscheck: missing=4, extra=9. The crosscheck tool now applies the recorded exact PHP token renames from the accepted P03 CSV, yielding missing=0, extra=5 without rewriting the classification proposal. After those recorded renames: missing=0, extra=5. The five additions (ImagePreset, ExtensionRegistry, ContractFiles, OutboxWriter, WebhookWorkerDoctorSlice) are already evidenced by accepted P03.1 map-delta.json and README.md exposure. No new classification decision or product marker is introduced; the classification TSV and ready-to-copy fixture expectations are unchanged. Baseline: R2=281, R6=453; R1/R3/R4/R5=0.

## Proven implementation repairs

- Original ApiSurface::fromRoot scanned development-only packages/testkit, producing R2=287 and R6=498 before correction. Excluding only testkit aligns the gate and platform with the nine product packages and the design's inventory. full has no src and no manifest. Fixture expectations remain byte-exact.
- Copied normative support files fail adopted Pint checks; apply mechanical Pint formatting and remove unused imports. Spi constants require explicit string types per AddTypeToConstRector. These repairs preserve attribute values and classification behavior; fixtures are rerun.
- Generator example's packages/*/ path terminates its own PHPDoc comment (parse error). Use packages/<package>/ prose. Pin subprocesses to PHP_BINARY and return failure immediately when either write run fails; do not mask failed generation with a subsequent comparison.
- Docs view example omitted exceptions used by chatomDocsCheckApiReference, yielding 38 failed existing claims. Include exception parents in the compatibility view. Facade claim assertion now consumes the view's accessor names directly. Existing contract and facade claim methods remain unchanged.
- Transfer the existing exact glossary exemption for the contractual attachment type "voice" from the deleted PHP snapshot to the generated attachments manifest; preserve the wire value and narrowly retain the same token exemption. Full-suite GlossaryTest demonstrated this required carrier migration.
- The disposable PHP 8.4 validation container lacked rg required by existing golden-sensitivity.sh; install ripgrep only there.
- Sequential tests use APP_ENV=testing and SQLite :memory:. Server-DB preflight is not applicable to this in-memory profile; PackageTestCase resolves the exact isolated connection. No external DB is accessed.

## Validation and review

composer check: Pint, PHPStan, Rector GREEN; 613 passed, 4 skipped (3972 assertions). composer test:packages: all package suites and dependency analysers GREEN. composer test:golden: 82 passed, 1 skipped (1328 assertions); contractual wire fixtures unchanged. Affected: 8 passed. PHP 8.5 classification + manifests: 4 passed; type-only comparison differences=0. Generator two writes + compare and --check GREEN, exactly nine manifests. Docs gate: 15 claims, 327 fences, no errors. Sensitivity: GATE-API red on the unclassified probe and all existing controls GREEN. Fixture files including the 11-line expected output are byte-exact against design. Crosscheck now missing=0 with five explained additions. See verification.json and the adjacent logs. Mandatory fresh review route: cursor/grok-4.7/high; executor codex/gpt-6-sol/high.

- PHP 8.5 type-only comparison initially found 39 differences because reflection resolves `self` in final-class/interface returns to their declaring FQCN. ApiManifest recovers declared `self`/nullable-self from the parsed source, preserving explicitly named return types. Product methods and PHP 8.4 manifest bytes are unchanged; repeat PHP 8.5 comparison requires type_differences=0.

## Review round 1 remediation

Fresh cursor/grok-4.7/high reviewed read-only (session 79a5ed19-e679-40eb-8328-76ccbbac7f88). Findings: one actual generator hash-glob defect, one lockfile observation, one active-item plan input defect.

- Restore the runtime manifest hash glob to packages/*/resources/contracts/php-api.json; the placeholder belongs only in the PHPDoc. Controlled fake-writer harness runs the exact generator in a disposable directory: drifting writes exit 1 with "non-deterministic", stable writes exit 0, failing subprocess exits 1. The actual nine-manifest generator is rerun afterward.
- composer validate --check-lock --no-check-publish exits 0 with only the existing exact-version warnings. Root composer.lock is ignored by the repository and was updated by composer require; it is not a tracked delivery artifact. The claimed stale content-hash is not reproduced.
- Archive the original collector byte-exactly from the P04 base Git commit as PublicApiSnapshot-before.php, point only P04.1 Inputs/Required Reads at that archive, and rebuild its bundle. This repairs recoverable active-run reads after the declared deletion without restoring retired product files or changing scope/acceptance. Plan lint after this local carrier repair retains only the two pre-existing P01 completion-note errors.
- The final crosscheck directly applies accepted P03 exact PHP token renames and reports missing=0, extra=5; the frozen classification TSV remains unchanged.
- PHP 8.5 self canonicalization and the regression test were completed while round 1 ran. Round 2 reviews these final changes and the exact remediation set.

## Final review

review: cursor/grok-4.7/high GREEN

Fresh second context b6b162f1-3339-4fd1-bfb4-df18795f90a3 verified the repaired generator, negative controls, lock validation, archived input/bundle repair, PHP 8.5 canonicalization, crosscheck and glossary carrier. Two rounds total. See review-round2.md and review-round2.json.

## Closure metadata repairs

The final delivery adapter required a handoff headed after P04.1 rather than the old P03.6. Update the typed continuation and checkpoint, preserving the owner follow-up section byte-exactly. P04.2 Inputs had only a prose mention of P04.3 despite the already normative strict D-P04-01 order; formalize the P04.3.state.md dependency and refresh its state. This repairs successor selection to P04.3 without changing product scope or acceptance. Post-close broad plan lint additionally exposes the pre-existing absent read-budget-v1 root contract already recorded by P03.1; no P04.1-local lint error remains.

The archived input reference and formal dependency repairs change the byte-bound global design fingerprint. Delivery correctly rejects unconditional P04.3 execution with PLAN_DESIGN_FINISH_MISSING. Handoff recommends design finish on frontier/high and independent GREEN design audit; the attested implementation/high executor cannot admit that route. P04.1 remains closed-green with current-spec validation and independent review. Existing finish/audit events are unchanged.

## Owner-requested completion of bookkeeping

D44 resolves the preceding design-fingerprint stop through the already accepted D38–D40 rebind precedent. Replacing exactly the two edited specs with their pre-P04.1 Git bytes reproduces the previous finished and GREEN-audited fingerprint cb8bed606aa0bbb0fce501f1d4d50e83dd80ba3b4648f57ebb391e9b8e22641c. The current fingerprint is f97d470fae18637321a6633439ee9e91414a3bd474b211ca971526e46bf15753. Existing audit lineage is reused transparently with new_independent_audit=false; no product design is changed. Gate returns PLAN_DESIGN_AUDIT_GREEN. The earlier recommendation to run design finish is superseded. Next execution is P04.3, followed by P04.2 in the already accepted D-P04-01 order.
