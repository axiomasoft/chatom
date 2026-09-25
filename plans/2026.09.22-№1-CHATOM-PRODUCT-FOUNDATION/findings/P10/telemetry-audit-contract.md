# P10.3 telemetry and A24 audit contract

**Item:** P10.3  
**Date:** 2026-09-25  
**Affirms:** D25, CH-306, A24, P04 ReceiptDiagnostics labels, P06 suppression enum

## Seam

Core binds `Chatom\Contracts\Telemetry\SignalRecorder` to `NullSignalRecorder` and
`Chatom\Contracts\Audit\AuditRecorder` to `DatabaseAuditRecorder`. Swap via
config-cache-safe FQCNs:

- `chatom.operations.signal_recorder`
- `chatom.operations.audit_recorder`

One in-process adapter (`RecordingSignalRecorder`) is tested. No exporter ships.

## SIG-* (E-SIGNAL)

| ID | Unit | Labels | Deny |
|:--|:--|:--|:--|
| SIG-SEND-OUTCOME | count | `operation`, `outcome` | panel, actor, channel, message, fingerprint, client key |
| SIG-OUTBOX-AGE | seconds + count | `outcome` | URL, secret, body, actor |
| SIG-DELIVERY-ATTEMPT | count | `outcome`, `failure_class` (SuppressionReason only) | body, URL, secret, actor |
| SIG-DLQ | count | `failure_class` when bounded | payload |
| SIG-PROJ-DRIFT | count | `projection` = `PRJ-*` | row ids, bodies |
| SIG-RECOVERY-FAIL | count | `outcome` | checkpoint token |
| SIG-CORR | n/a | none on metrics | correlation lives in traces/audit only |

`LabelGuard` coerces unknown `operation` to `other`, maps receipt conflicts to
`conflict`, and drops unknown `failure_class` values. Cardinality stays inside
the closed enum even when callers pass many dynamic ids.

## A24 (E-AUDIT)

Durable table `chatom_audit_records` on the application connection. Target keys
are allow-listed (`channel_id`, `message_id`, `member_id`, `endpoint_id`,
`topic_id`, `role`, `action`, `reason_code`, …). Bodies, notes, documents,
secrets, and URLs never persist.

| ID | Hook | Outcome |
|:--|:--|:--|
| AUD-ROLE | `ChannelService::updateRole` after commit | membership transition code |
| AUD-REMOVE | `removeMember`, channel `delete` | membership / channel transition code |
| AUD-MODERATE | forum hide / restore / accept after commit | `created` |
| AUD-ENDPOINT | endpoint create / disable / revoke / rescope | `created` / `disabled` / `revoked` / `rescope` |
| AUD-REPAIR / AUD-REDRIVE | `RepairService` / `DlqRedrive` after dry-run or attempt | `dry-run` / `applied` / `refused` / `suppressed` |

## Evidence

| Claim | Proof |
|:--|:--|
| Closed labels / cardinality | `tests/Unit/Telemetry/LabelGuardTest.php`, `tests/Feature/Telemetry/BoundedSignalsTest.php` |
| Nested redaction + exception context | `tests/Unit/Telemetry/RedactorTest.php` |
| No-op default + one adapter | BoundedSignalsTest no-op vs recording adapter |
| A24 role/remove | `tests/Feature/Audit/MembershipAuditTest.php` |
| A24 moderate without note | `tests/Feature/Forum/ForumModerationTest.php` A24 example |
| Delivery attempt labels | BoundedSignalsTest ack success |
| Recovery fail without token | BoundedSignalsTest not-member snapshot |
| A24 repair/redrive | `tests/Feature/Repair/ProjectionRepairTest.php`, `tests/Feature/Repair/DlqRedriveTest.php` |
