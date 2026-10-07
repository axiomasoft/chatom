# P11 audit corrections — external research (2026-10-07)

Captured by the plan-correction session (claude-opus-5-5) through Perplexity. These are design inputs for D30, P11.6 and P11.7, not normative text.

## R1 — Laravel S3 disk: `url('')` and storage identity

Query: Laravel `Storage::disk('s3')->url('')` throws "Key expected length >= 1"; best practice for persisted file references.

- `FilesystemAdapter::url()` generates the URL of a *file*. On the S3 adapter without a configured `url`, the AWS SDK builds the object URL, so an empty path reaches SDK key validation and throws. With a configured `url`/CDN base, it concatenates and appears to work. Behaviour therefore depends on the disk configuration (laravel/framework 13.x `src/Illuminate/Filesystem/AwsS3V3Adapter.php`).
- Recommended: persist the disk name and the disk-relative path returned by the upload, and derive the public or temporary URL when presenting the file. `delete()` and `temporaryUrl()` take disk-relative paths (Laravel 12.x filesystem docs).
- URL→key inversion is not universally safe. Accept it only against a trusted base. Match the origin and path prefix, never an arbitrary substring. Decode once, with `rawurldecode`, and reject unknown or ambiguous values. Do not pass an already root-prefixed key back to a disk that applies the root itself.
- Storage deletes are not transactional. Keep the reference until the delete succeeds (a retrying sweeper).

Applied in D30: `storage_key` = disk-relative key. URL locators are accepted only through a round-trip check, `disk->url(candidate) === locator`, so `url('')` is never called.

## R2 — Performance gates on GitHub-hosted runners

Query: best practices for performance regression benchmarks in CI on GitHub-hosted runners (paired A/B, A/A calibration, advisory vs required, thresholds, timeouts), 2025–2026.

- Compare base and candidate in the same job, sequentially and interleaved (ABBA), with identical fixtures and warm-up. Setup goes before timing. Keep the raw samples and the environment fingerprints (CodSpeed, "benchmarks in CI without noise", 2025; github-action-benchmark).
- Calibrate the whole decision rule with A/A runs on the intended runner class across different jobs and times before making the check blocking. Until then, the check is advisory: visible but not required. Count INCONCLUSIVE as neither pass nor fail. Never rerun until green.
- Choose thresholds per benchmark. An I/O- or lock-heavy benchmark needs a wider gate than a stable CPU benchmark. There is no universal threshold.
- Layer the timeouts: a per-process watchdog, a measurement-step `timeout-minutes`, and a job `timeout-minutes` that leaves headroom for setup and reporting (GitHub workflow syntax). A timeout is invalid/inconclusive, not pass.

Applied in D30: perf-smoke stays advisory per D26 §6. Job timeout 45 min, measurement step 32 min, Composer cache. Promotion to a required check is an owner gate after 5 A/A runs on GitHub.
