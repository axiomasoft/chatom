I'll review only the six final repairs and the PHP 8.5 canonicalization against the current spec and evidence, without reopening parts round 1 already accepted.The generator glob is now a real wildcard. I’ll check the repair evidence and the PHP 8.5 return-type change against the spec, without reopening the accepted baseline.**GREEN.** Round 2 acceptance holds. The three round-1 defects are closed, and the PHP 8.5 return canonicalization does not change the public contract.

`review: cursor/grok-4.7/high GREEN`

1. **Manifest determinism.** `scripts/generate-api-manifest.php` hashes `packages/*/resources/contracts/php-api.json` at runtime. The `<package>` placeholder stays in the docblock. The script pins `PHP_BINARY` and exits 1 when a Pest run is non-zero, before the hash compare. The drift control prints `php-api manifests are non-deterministic` and exits 1; the stable rerun exits 0; the subprocess failure exits 1. `generator.log` records two writes and a compare (21 assertions). `manifest-check.log` matches the nine manifests.

2. **Lock.** `composer validate --check-lock --no-check-publish` exits 0. The log contains only the existing exact-version warnings. `composer.lock` is gitignored, so a clean git diff does not mean the lock is stale.

3. **Deleted snapshot input.** Bundle input 10 and required read 5 are `artifacts/P04.1-execution/PublicApiSnapshot-before.php`. Scope, Files, and Validation are unchanged. `plan-lint-repaired.log` has only the two existing P01 completion-note errors. `PublicApiSnapshot.php`, `PublicApiSnapshotTest.php`, `api-surface.snapshot.php`, and `update-api-snapshot.sh` are absent on disk. The index still lists those deletions until they are staged after this review.

4. **PHP 8.5 `self`.** `ApiManifest::returnType` keeps declared `self` and `?self` as `\self` / `?\self`, and leaves an explicit class return on the reflection string. The regression covers both on a final class. PHP 8.5 classification plus manifests passed 4 tests, and `php85-types.log` is `type_differences=0`. A manifested fluent signature is still `static fromArray(array $data): \self`. `ChatManager::extend(): static` remains `\static`.

5. **Crosscheck.** Exact PHP tokens are renamed in memory from the P03 CSV. The frozen classification TSV is not rewritten. `crosscheck.log` is `missing_in_baseline=0` and `extra_in_baseline=5`: `ImagePreset`, `ExtensionRegistry`, `ContractFiles`, `OutboxWriter`, `WebhookWorkerDoctorSlice`.

6. **Glossary.** The G09 preserve for `"voice",` now sits on `packages/attachments/resources/contracts/php-api.json`, on the `AttachmentType::Voice` case. Sensitivity still shows `GATE-API`, `GATE-GLOSSARY`, and `GATE-DOCS` red only on their probes.

Recorded validation matches that result: `check` 613 passed / 4 skipped, packages, golden, docs (15 claims), and the 8 affected tests are green.
