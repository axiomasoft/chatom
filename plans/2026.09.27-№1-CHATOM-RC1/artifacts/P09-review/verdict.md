verdict: findings:3

# P09.6 — Review P09

Date: 2026-10-04. Reviewer: codex/gpt-6.1-sol/xhigh, fresh session
`01a105a0-09b0-78c0-9277-b225762ee2e4`.
Candidate: `b6ff125ef6a4a37ffa6580244668d66b31060c18`.
Phase baseline: `62987df55f375972c8575ee99afd04ebdc8f912f`.
The declared product paths were clean before and after validation. No product or test edits were made.

**Acceptance: RED.** The requested review artifact is delivered, but P09 is not GREEN:
the mandatory package carrier failed, and the CI secret-scan exclusions exceed D15/P09.5.
Product repair belongs to the owning items below; this read-only invocation does not authorize it.

## Review boundary and provenance

Inputs: D15, D17, P09 phase context, P09.1–P09.5 specs and completion states,
the security/pipeline/probe sections of `audits/2026-09-25-audit.md`, and the phase diff.
Also inspected the actual package/CI/configuration/test consumers of the changed boundaries.

The actual journal differs from D17's planned executor split: sol/high executed P09.2–P09.4;
Grok 4.7 independently reviewed them in `artifacts/P09.2-P09.4-grok-review/`.
Their unchanged implementation is supported by that review and its final repair verification,
not represented as a new cross-model review by sol. This session independently reviews Grok's
P09.5 and examines integration seams, including the production audit recorder omitted by the
fake-recorder tests. The literal P09.6 requirement that the reviewer differ from every
P09.2–P09.5 executor remains an unresolved contract discrepancy; a clarification was requested.
P09.1 internals were not re-reviewed; its accepted Grok review is reused, and only its delivery,
secret-store, matrix and fuzz connections are checked here.

## Findings

| ID | Severity | Axis | Confidence | File:line | Failure scenario | Owning item |
| --- | --- | --- | --- | --- | --- | --- |
| R1 | major | Package validation/dependencies | CONFIRMED | `packages/attachments/tests/Feature/AttachmentResolvedSpacePathTest.php:131`; `packages/attachments/composer.json:59` | New direct Mockery use is undeclared; `composer test:packages` exits 1 in attachments `deps` and never reaches the remaining packages. | P09.3 |
| R2 | major | CI secret scanning | CONFIRMED | `.gitleaks.toml:16`; `.gitleaks.toml:18` | Global path exclusions suppress every detector for all plan evidence and the whole root manifest, including future real credentials. | P09.5 |
| R3 | minor | Secret rotation → durable audit | CONFIRMED | `packages/webhooks/src/Internal/Services/EndpointAudience.php:228`; `packages/core/src/Audit/Internal/DatabaseAuditRecorder.php:94` | Rotation's `version` field is filtered out before the default recorder persists the audit target. | P09.2 |

### R1 — Restore the isolated package dependency gate

The phase introduces `Mockery::mock(Authorizer::class)` at line 131 of the attachments
space-path fixture. Its package manifest declares Testbench/Pest/testkit but not
`mockery/mockery`. The existing analyser scans dev usages and reports exactly:

```text
Found 1 shadow dependency!
  • mockery/mockery
      e.g. Mockery in tests/Feature/AttachmentResolvedSpacePathTest.php:131
```

`scripts/test-packages.sh:22` runs `composer deps` after each package's tests;
`set -euo pipefail` aborts the carrier at this first package. Attachments' 203 passing
tests therefore do not imply that the required whole-package check passed.
This is a candidate regression: the Mockery call is new in the P09 diff, rather than
an unrelated worktree or baseline failure.

Owning continuation: P09.3 should either declare the directly used test dependency
with the appropriate package lock update, or replace this new use with a local
implementation of the contract. Keep the dependency gate enabled, then rerun the
original `composer test:packages` carrier to reach all packages.

### R2 — Narrow false-positive suppression to the demonstrated false positives

The global `[allowlist].paths` contains `(^|/)plans/` and `^composer\.json$`.
Those patterns exclude entire paths for every rule. They are not restricted to
the `generic-api-key` digest/script-name false positives described in P09.5's completion notes.
A detector-recognizable credential in a future `plans/.../artifact.log`, or an inline
credential in the root Composer manifest, is excluded even though its content has
no relationship to those false positives. This follows directly from the global
path exclusions; no credential was planted in the repository during this review.

D15/P09.5 authorize test canary/fixture exceptions, and P09.6 explicitly checks
for absence of broad allowlists. The recorded rationale for existing false positives
does not authorize excluding every future byte of these paths. The new security
documentation also incorrectly describes the allowlist as only test canaries/fixtures.
The clean gitleaks result below is real, but qualified by these exclusions.

Owning continuation: P09.5 should replace these two global path exceptions with
bounded, rule/content/fingerprint-specific exceptions for the demonstrated false
positives, retaining detection of unrelated credentials in the same paths.
Verify the pinned scanner and a synthetic sensitivity control, and align the docs
with the actual exclusions. No new broad history scan is required in this review.

### R3 — Preserve the version in the production rotation audit

`EndpointAudience::rotateSecret()` sends
`['endpoint_id' => $id, 'version' => (string) $version]` to `AuditRecorder`.
`ChatomServiceProvider.php:341` selects the database recorder by default.
That recorder calls `target()` before inserting the row, and its `TARGET_KEYS`
at lines 25–45 lacks `version`. The loop at lines 93–95 therefore discards it.
The persisted target contains the endpoint id without the rotated key version,
contrary to D15/P09.2 and `docs/realtime/webhooks.md`.

`SecretStoreTest.php` checks this payload using `RecordingAuditRecorder`, which
keeps the unfiltered target; the no-leak test also replaces the production recorder.
Both remain GREEN while the actual durable audit loses this safe identifier.
This finding concerns traceability, not disclosure of key material or a failed rotation.

Owning continuation: P09.2 should preserve the decimal version through the core
audit target filter and verify a rotation with the default database recorder.
Keep plaintext key material excluded. Static tracing confirms this finding;
no additional behavior test outside P09.6 Validation was run.

## Executed validation

`PHP84` used the available PHP 8.4.1 CLI (`php`). Tests used `APP_ENV=testing`,
`DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`. The inspected testkit selects an
in-memory database and the matrix uses a process-owned fake attachment disk.
No PostgreSQL/MySQL or application database was used.

| Command | Exit | Result |
| --- | --- | --- |
| `php vendor/bin/pest tests/Integration/Security` | 0 | 1209 passed; 2073 assertions; 219.47s. Includes authorization coverage/sensitivity, six no-leak scenarios and both seeded fuzz suites. |
| `COMPOSER_PROCESS_TIMEOUT=900 composer test:packages` | 1 | Attachments: 203 passed, 1 PostgreSQL-only skip, 638 assertions. Then shadow dependency `mockery/mockery`; subsequent packages not executed. |
| `composer test:api-manifest` | 0 | 3 passed; 23 assertions. |
| `docker run --name chatom-p096-gitleaks --mount "type=bind,source=$PWD,target=/repo,readonly" -w /repo ghcr.io/gitleaks/gitleaks:v8.24.2 git --redact --config .gitleaks.toml .` | 0 | 451 commits, 74.05 MB scanned; no leaks found under the current exclusions. |

The declared Docker command with `--rm` was refused by the `security.safe-dirs`
PreToolUse hook before execution. The same pinned scanner, Git input, config and
redaction options were run with a read-only bind mount and no container removal;
scanner behavior is unchanged. The named stopped container is retained.

Full logs are local provenance, not portable execution inputs. Their result summaries
and the failure diagnostic above are persisted in this verdict:

| Local log | SHA-256 |
| --- | --- |
| `/tmp/chatom-p096-security.log` | `b3602f79a9446342828dd727a4734cb2905bee9a6f70a6b7c573b70f7d039867` |
| `/tmp/chatom-p096-packages.log` | `330e30192a94b171e68b3e8764000780c616f637db0e864f4000ece0066f6297` |
| `/tmp/chatom-p096-api-manifest.log` | `96d990ec5043f45eb38984eafc6524f7def486ef9eed7ad6c336a28e03bc2f04` |
| `/tmp/chatom-p096-gitleaks.log` | `7dd68ba16e944f6d6fe8c82e427c34bb5c20d29af8255ef4f24e0368966c5786` |

## Other axes and evidence limits

- Delivery rechecks redirect destinations through `DeliveryGate::egress`, pins the
  inspected address and disables automatic redirects. The secret-store integration
  reads an opaque key immediately before HMAC; queued jobs retain scalar identities.
  Existing P09.1 negative controls and repaired IPv6 translation-prefix review are reused.
- Upload calls the public `Authorizer` with `SendMessage` before staging/bytes in PHP
  and HTTP. The matrix executes real entries and compares stored state and files for denials.
  Locator rejection covers decoded traversal, absolute paths, backslashes and control bytes.
- The probe guard precedes executable discovery/process creation and checks realpath,
  regular-file/symlink status, permitted temp roots, audio MIME and input size.
  Both media inputs use `file:` and the file-only protocol whitelist; ffmpeg uses
  `-nostdin`. Timeout/output bounds remain present. P09.3's package media/marker
  evidence is reused; the present broad package command aborted before voice-message.
- Matrix coverage reads the compiled operations and registered mutating named routes.
  Its sensitivity controls weaken actual authorize/reauthorize handlers and require a
  real unauthorized transition. The in-suite coverage and sensitivity controls passed.
- Egress/document fuzz is seeded and uses a private PRNG; the NUL regression is explicit.
  The text-length case exercises `MessageLimits::exceedsLength`, not an actual send/edit
  rejection. This review does not treat it as a proof of all write-pipeline behavior.
- The security job runs dependency audits plus the pinned scanner; Dependabot covers
  root/package Composer manifests, npm and Actions. API manifests are synchronized;
  UPGRADING records fail-closed egress migration and the stronger upload authority.
  The dependency audits themselves were not repeated outside the four declared checks.
- Existing non-gating baseline risks are retained: lost revision increment in concurrent
  `EndpointAudience::update`, and a trusted agent callback occurring before downstream
  membership refusal. Their owning continuations remain the bounded webhooks concurrency
  repair and a separate core-agent reauthorization decision, as recorded in the Grok triage.
  The matrix proves absence of persisted replies after membership loss, not absence of
  external host-callback effects. Neither baseline risk is newly attributed to this phase.

## Owning continuation

Design/admit the bounded owning repairs for **P09.3 (R1), P09.5 (R2), P09.2 (R3)**,
preserving this review as evidence. Resolve the actual-reviewer contract discrepancy
before asserting P09.6 independent acceptance. P09 phase closure and P10 were not executed.
