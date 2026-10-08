# P12 quality reconciliation and P13 handoff

The current candidate is bound by [source-fingerprint.json](source-fingerprint.json). Historical item evidence describes its own source revision; current aggregate acceptance validates the candidate after those changes. All independent reviews remain the owner-requested evidence of their original items; this item starts no review.

| Item | Recorded outcome | Evidence |
| --- | --- | --- |
| P12.1 | done | [validation](../P12.1/validation.md) |
| P12.2 | done_with_deviations | [validation](../P12.2/validation.md) |
| P12.3 | done | [validation](../P12.3/validation.md) |
| P12.4 | done | [validation](../P12.4/validation.md) |
| P12.5 | done | [validation](../P12.5/validation.md) |
| P12.6 | done | [validation](../P12.6/validation.md) |
| P12.7 | done | [validation](../P12.7/validation.md) |
| P12.8 | done | [validation](../P12.8/validation.md) |
| P12.9 | done | [validation](../P12.9/validation.md) |
| P12.10 | skipped | D31 → P15; no completed mutation score claim |
| P12.11 | skipped | D31 → P15; no completed mutation score claim |
| P12.12 | skipped | D31 → P15; no completed mutation score claim |
| P12.13 | done | [validation](../P12.13/validation.md) |
| P12.14 | CI/configuration convergence | [validation](validation.md); V1–V6 logs and mirror runs |

| Outcome | Owning items | Current check |
| --- | --- | --- |
| PHP max+strict source and no baseline | P12.1, P12.6–P12.9 | V1, final all-mode policy |
| Complete public typing and aggregate ≥99.5% | P12.2 | V1 public profile/type report, D34 exact member exceptions |
| Strict types/comments/final/readonly | P12.4 | V1 final policy; mirror synthetic controls |
| JS declarations/Knip/merged owner coverage | P12.5 | V3 and mirror Node 22/24 jobs |
| Mutation runner/scope/refusal | P12.3 | V4 config-check and mirror infrastructure controls |
| Owning BC preparation and refusal | P12.13 | Historical native core reports; V6 self-test |
| Blocking CI and owning matrix | P12.14 | Mirror workflow validation; PHP/JS/infrastructure jobs |

## Defects and exact exceptions

- P12.14 repaired the stale isolated CI `delivery` row and added broadcasting/webhooks/testkit.
- Testkit now has package unit tests but no Composer `test` script. The common owning wrapper selects its root Feature/Testkit harness plus owning unit suite first, with an explicit test User model and the existing clean Testbench launcher. Initial configuration failure and corrected 22 tests/87 assertions remain in the testkit logs.
- API sensitivity previously inserted a probe into live core source. It now copies source/manifests to its disposable directory and invokes the same ApiSurface classifier there.
- Baseline sensitivity uses an independent synthetic count-one fixture, preserving empty production baseline behavior.
- P12.2 remains `done_with_deviations`: D34 accepts additional exact nested PHPDoc generic boundaries, with per-member tests, after the broad AST detector was corrected. No wildcard or PHPStan suppression was added. D29 extension/mixed inventories and precise Rector SPI exceptions remain active.
- The support-matrix docs scanner now compares Laravel/PostgreSQL major families and recognizes exact driver declaration vocabulary; positive historical-version controls and negative unsupported-family/MariaDB-claim controls pass. Supported matrix axes are unchanged.
- Independent mutation controls reject security MSI94, consistency MSI89 and general covered MSI89.9 with passing total MSI.
- Core frozen API snapshot had stale legacy config aliases inherited from a published Testbench skeleton. Deterministic clean generation repairs exactly 12 platform.config paths to current source defaults; the full native type inventory is byte-equivalent. Generator and Composer check now use the same clean harness. See manifest-semantic-diff.json and api-clean-testbench-final.log (5 tests/25 assertions); runtime/native/wire contracts are unchanged.
- Existing source defects and regressions belong to their P12 owning validation artifacts; P12.14 also removes mirror-proven unused private parameters/assignments in owning source; observable behavior and public/native/wire signatures stay unchanged. Fresh Rector compatibility uses nullsafe ActivityRebuilder row access and an explicit ForumPostVote early return, preserving stored null values; 17 forum cases and 5 repair cases pass. The PDO connection is still explicitly released via unset. Affected tests and final PHPStan 2.3 aggregate checks validate the correction.
- Configured ax1oma mirror refused runner starts due billing. The prior owner-designated axiomik mirror is used for actual qualification; both attempts are recorded.

## Honest incomplete outcomes

P12.10–P12.12 are **skipped by D31**, transferred to P15.2–P15.4. Production MSI, full root/all-package suites, full database matrices and all-package BC preparation are not claimed by P12.14. P15.1/P15.5 retain their qualification responsibilities. Mirror manual `quality_only` / `infrastructure_only` modes explicitly skip those jobs; PR/scheduled defaults remain blocking.

P11.5 evidence is unchanged: A/A experiments 4 and 5 remain deferred under D27; the five-run V3 exited 2 after PostgreSQL SIGILL/kernel Machine check errors; original aggregate V4 timed out and later component execution found two stale checks repaired with targeted evidence. No five-run qualification or calibrated local policy is claimed. See [P11.5 validation](../P11.5/validation.md) and [calibration](../P11.5/calibration.md). P14.6 retains freeze-time performance qualification.

## P13 commands and evidence

Use `composer quality:php` and `pnpm quality:js` after affected source changes; `scripts/check-affected.sh --base <ref> --dry-run` supplies owner/dependent commands. Preserve exact policy inventories and API/wire/ownership contracts. Missing/changed source, test or config fingerprints invalidate reused reports.

Use `composer test:api-manifest`, `composer test:api-classification`, `composer test:contracts`, `composer test:ownership` and `composer test:docs-claims` for contract/docs changes. For testkit use `bash scripts/test-quality-packages.sh --packages=testkit`. Heavy convergence remains P15; release BC enforcement requires the explicit P14 tag baseline.

CI is tested only through the mirror. Record immutable snapshot SHA/run URLs and actual job outcomes. Manual quality_only + skip_js reuses already qualified Node22/24 evidence after PHP-only tooling changes; default PR/scheduled JS gates remain enabled. [Quality commands and floors](../../../../docs/development/quality.md) document the tool authorities and manual modes.
