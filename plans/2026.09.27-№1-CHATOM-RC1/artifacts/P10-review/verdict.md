verdict: findings:1

# P10.7 — Review P10

Date: 2026-10-05. The single broad independent review completed with FINDINGS:
**one Major, CONFIRMED**, owned by P10.3. All eight declared checks passed.
Phase P10 is not asserted GREEN. No Chatom product, test or plan specification
was changed; this read-only item returns the bounded owning continuation.

## Findings

| ID | Severity | Confidence | Axis / location | Failure scenario | Owner |
| --- | --- | --- | --- | --- | --- |
| R1 | Major | CONFIRMED (static call-path proof) | problem+json confidentiality; `packages/core/src/Operations/Exceptions/ReceiptContentionException.php:34`, `packages/core/src/ChatomServiceProvider.php:613` | A deadlock, serialization failure, lock wait timeout or SQLite busy error during a `chatom.*` HTTP operation is wrapped as `receipt_contention` / HTTP 409. `fromQuery()` appends the driver exception text. The renderer exposes that text as `detail` even with debug disabled, potentially disclosing SQL and interpolated request bindings. | P10.3 |

The receipt store catches QueryException at
`packages/core/src/Operations/Internal/Persistence/ConnectionIdempotencyReceiptStore.php:173`
and `:178`; `exposeDriver():556–559` wraps contention as ReceiptContentionException.
`ErrorCode::ReceiptContention` belongs to Conflict (`Errors/Enums/ErrorCode.php:86`),
which `Http/Internal/Contract/ErrorStatus.php` maps to 409. The registered
ChatomException renderer calls `renderChatomException()`; its `status >= 500`
mask never applies to this 409. Line 34 explicitly copies the underlying exception
message. The reviewer found no test that asserts this response is sanitized.
No new test or reproduction command outside P10.7 Validation was run.

R1 repair direction: keep an actionable, stable safe retry message on the wire;
retain the original exception as `previous` for internal diagnostics. Add an owning
P10.3 regression proving that a contention exception with sensitive driver text
returns a safe HTTP 409 problem when debug is disabled. Preserve `receipt_contention`,
409 and retry semantics. This report does not prescribe masking every safe 4xx message.
The code-specific safe-detail contract is D19 §5; RFC 9457 §5 also addresses avoiding
implementation detail disclosure in problem responses.

## Review provenance

Requested reviewer: `grok/grok-4.7/500k`, high effort, fresh native read-only session.
Executor session: `01a10b0b-86fc-76c2-80ea-9bdbdbabc741`.
Durable run: `721608bb9cc1f359725a0cd9533d0469fd279b65aee1c2038f3b17caa167043e`, attempt 1.
Product HEAD: `015d4299d3fbf97feab7d3d2e8b8b9961e3e6036`.
Phase baseline: `afcaa39394f675a58989a010d6b46b8c52acfb75`, the commit containing
P09 closure recorded in journal at 2026-10-04T10:55:26Z. The phase diff covers
535 changed files under the specified product roots; the prepared review also
includes relevant app/example, dependency-lock and client gate changes.

## Completed validation

All eight commands declared by P10.7 executed and returned exit 0. PHP84 was
resolved through a temporary launcher with `php8.4` first on PATH: PHP 8.4.26.
Node 24.12.0, pnpm 12.6.0. PHP tests used `APP_ENV=testing`, SQLite `:memory:`
and the existing package testkit guards. No application or server database was used.
The product roots were clean before and after checks and HEAD stayed unchanged.

| Declared command | Exit | Duration | Log / SHA-256 |
| --- | --- | --- | --- |
| `PHP84 composer test:packages` | 0 | 193.174s | `packages.log` / `37e205930dc00d6ee8d6356f4756484de39b50b005bce48ca64e6a424ed55240` |
| `PHP84 composer test:api-manifest` | 0 | 25.66s | `api-manifest.log` / `70dcc55a248348cce10f4239b013aad3e6f361b6134e340d2007936574be24b1` |
| `PHP84 php vendor/bin/pest tests/Integration/Contracts` | 0 | 25.57s | `contracts.log` / `60e892ac87701134ad5b8a3e331a2919316cd87241d803b4e9eba73716ea5bfe` |
| `PHP84 php scripts/build-contracts.php --check` | 0 | 0.121s | `build-contracts.log` / `e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855` |
| `pnpm generate:wire --check` | 0 | 0.544s | `generate-wire.log` / `7d8ebeb90d7e736a15c541b75c8ac353f5c8e6c4f3e71cfc7ca9f6fecf46c042` |
| `pnpm -r lint` | 0 | 12.402s | `js-lint.log` / `24f71197dce513a5bd7e0d03dd3f0c2975a3754cb1c4ee56f0bc7d7187c9fd14` |
| `pnpm -r test` | 0 | 8.586s | `js-test.log` / `1148c1c1e13be5d53155705399f2763d9d1c7e46e7c0f78c2febbe15ddbc062c` |
| `pnpm size` | 0 | 0.17s | `size.log` / `78d94fb9583063e6965e96110b2467b2893a528421b75055063dc9abbd71c2ae` |

Logs and receipt are under
`artifacts/P10.7/declared-validation/5af2a844a8da46fe25d1e27a4728677b2183047f3b71d4090b414c702893776c/declared-commands-1/`.
The validate-evidence receipt is complete and candidate_fresh=true; its candidate
binds the initial review checkpoint. Product freshness is separately supported
by unchanged HEAD and clean tracked product roots. These logs are validation
provenance, not a completed independent review.

Package tests: attachments 203 passed/1 skipped; broadcasting 16 passed;
core 507 passed/27 skipped; forum 251 passed/2 skipped; poll 23 passed/1 skipped;
presence 77 passed; search 29 passed; voice-message 67 passed;
webhooks 186 passed/2 skipped. All 10 package dependency gates passed;
testkit has no PHP test suite. The skipped tests retain their database-specific
limitations; no PostgreSQL/MySQL assurance is claimed.

API manifest: 3 passed/23 assertions. Integration/Contracts: 26 passed/550 assertions.
Wire generation: 25 files current. JavaScript workspace: 338 tests passed.
ESLint returned zero errors/warnings. Every declared size entry is within budget;
size measured the existing dist outputs, without claiming a fresh build or
repeating publint/attw outside P10.7 Validation. Prior package publication and
conformance evidence remains in P10.1–P10.6 completion records.

## Runtime and review evidence

`plan-work validate` attempt `native-1` failed before starting tests because the
runtime treated the design shorthand `PHP84` as an executable; E17 exited 127,
and E18–E21 were not executed by that attempt. Its immutable RED receipt remains
at `artifacts/P10.7/validation/b27ad8263b9172901b23d5a428f153f7685bf0a3489f589b3c81fe63b99e2c3e/native-1/`.
The contract also retains the last multi-command Validation bullet as Markdown.
No frozen plan text or terminal receipts were manually rewritten to work around it.
The actual declared checks above ran through the existing validate-evidence facade.

Transport attempt 1 used fresh native session
`01a10b12-66ed-7842-be44-90960da8f981` on `grok-4.7/high/500000`.
Candidate: `de2c6f4222bcc05a3d610d41511621977e34904d73b0b92b76201d64098a5562`.
It was interrupted after consulting 18 files when ReadLedger rejected a native
read of `packages/webhooks/src/Internal/Services/SignatureVerdict.php`, deleted
in P10.2. Status: incomplete, action: retry-transport. No final verdict or terminal
provider usage exists, and no completed review round was consumed.
Evidence: `artifacts/P10.7/owner-review/attempt-0001/` (receipt, native output,
provider route, heartbeat and stderr); original packets are unchanged.

The owning Task source was repaired at
`/home/vostrikov/projects/packages/swissknifeman/packages/task/lib/task/review_sources.py`:
missing repository-local reads bind absence and verify that the file does not
reappear. Directory reads and escaped paths still fail. Focused verification:
4 new ledger tests, 19 ACP tests and 53 review-packet tests passed. New tests:
`packages/task/tests/test_review_read_ledger.py` in that owning repository.
This is an uncommitted source fix; no published SKM release or cache change is claimed.
No Chatom product, tests or specifications were edited.

The next packet was prepared, but launch refused before prompting because the
live Task sources changed after preparation (`REVIEW_RUNTIME_MISMATCH`).
A subsequent preparation failed with `NameError: packet_dir` in review_packet.py.
The owner confirmed that another session is still editing the Task source.
Those concurrent changes were preserved. After the corrected runtime stabilized,
one fresh transport was launched and completed as recorded below.

## Completed broad review and owning continuation

Transport attempt 2 completed on the exact selected route in fresh native session
`01a10b1c-b569-7ef1-af3c-136fc9f912fd`. Verified capacity: 500000 tokens; effort high;
modelUsage: `grok-4.7-build`; stopReason=end_turn; terminal usage complete.
Candidate: `c4fb891ae3af42e862011a3bf58c3a4c1b89961b0196412d61b027943a39cd61`.
The native receipt reports FINDINGS with one Major and reducer action
`return-owning-continuation`. This is the first completed broad round; no second
completed audit or independent GREEN is claimed. The earlier external-wait
checkpoint was superseded by this completed review after the owner instructed
the executor to continue. Full immutable evidence:
`artifacts/P10.7/owner-review/attempt-0002/{receipt.json,output.json,provider-route.json,read-ledger.json}`.

The bound inventory contains 546 product members and 34 supporting members.
The read ledger records 60 consulted files; it does not prove that every bound
member was read directly or establish semantic completeness. Source/schema and
generator inspection plus the declared tests support generated artifacts. The
preliminary report was one bound input; this final report is derived afterward.
All actual phase product bytes stayed at the same clean HEAD throughout.

The native Markdown execution defect was repaired in the owning Task
`lib/task/plan_work.py`: every inline command/result clause executes, and an early
failure cannot be masked by a later command. Five focused carrier tests and
32 existing plan-work tests passed. The original acceptance carrier remains in
receipts; no frozen plan specification was edited. The final artifact's native
validation uses attempt `native-final-1` under `artifacts/P10.7/validation/`;
its independently written receipt owns that attempt's actual result.
Both Task fixes remain source changes in the owning worktree; no release/cache
publication is claimed, and concurrent owner work was preserved.

Return **R1 to the owning P10.3 repair** and run affected checks there. Reuse this
completed independent finding and the unchanged product's successful validation.
D22 does not authorize an automatic second independent pass after repair.
P10.7 excludes product fixes; P11 remains outside this invocation.

No phase closure, release, push, tag or second completed audit is authorized or claimed.

## Normative inputs

The prepared packets include D19, P10 phase context, P10.1–P10.6 specs/completion
states, relevant D20–D24 amendments, P10.6 reconciliation exceptions and existing
wire-standard research. The orchestrator checked these primary standard sources:

- [CloudEvents 1.0.2 specification](https://github.com/cloudevents/spec/blob/v1.0.2/cloudevents/spec.md)
- [Standard Webhooks specification](https://github.com/standard-webhooks/standard-webhooks/blob/main/spec/standard-webhooks.md)
- [RFC 9457](https://www.rfc-editor.org/rfc/rfc9457.html)

The standards and normative inputs underpin this completed FINDINGS review;
no conformance GREEN is claimed.
