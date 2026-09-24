# P04.5 replay lifecycle

Replay reads the committed receipt and the current projection. The client key is not access. `idempotency.ttl` is not retention. Fingerprint version 1 stays comparable; an unknown version writes nothing.

## Decision

| Case | Projection | Receipt | Another write |
|:--|:--|:--|:--|
| Same actor, still a member, resource active | Current message, same id | stays `committed` / `active` | no |
| Membership removed | `NotAMemberException`, no body | stays | no |
| Other actor, same client key | That actor's own message | a different row | their own send only |
| Soft delete, delete-for-self, delete-for-everyone | Content-free frame: same id, null body and content | `resource_deleted` | no restore |
| Purge | `MessageNotFoundException`, no body | `resource_purged`, key kept | no new message |
| Stored fingerprint version not supported, or different from the caller's version | `fingerprint_version` | row unchanged | no |
| Caller presents an unsupported version | `UnknownFingerprintVersionException` before insert | no new row | no |

Purge is `not_found`, not a tombstone. The body is not returned and the key is not freed. Soft delete keeps the frame because the row still exists; the frame has no content. Core does not store a per-viewer hide table (`docs/reference/data-model.md`), so delete-for-self and delete-for-everyone both tombstone the row. The `MessageDeleted` scope is still carried on the event.

Expiry follows D19: no `expires_at`, no numeric horizon. A late retry of a committed key is still that receipt. `chatom:prune` counts protected receipt rows and deletes none of them. Webhook `--days` does not apply. Running prune twice does not make the key reusable.

## Fingerprints

Supported versions: `1`. Current version: `1`. Version 1 remains readable. A row whose `fingerprint_version` is outside that set conflicts and is not rewritten, which is the mixed-version result for a rolling deploy. Configuration compile checks that the current version is supported. Changing `idempotency.ttl` does not rewrite digests.

## Diagnostics

`ReceiptDiagnostics` exposes `RCPT-RET-001`, horizon `none`, the supported version list, and the label names `operation` and `outcome`. Operation labels are `message.send`, `extension.act`, or `other`. Client keys, actor ids, and fingerprint digests are not labels.

## Evidence

| Carrier | Where |
|:--|:--|
| ACL revocation, foreign actor, soft delete, both delete scopes, purge | `tests/Feature/OperationReplayAuthorizationTest.php` |
| Prune keeps in-flight and committed rows, ignores ttl, replay does not resurrect | `tests/Feature/OperationReceiptRetentionTest.php` |
| Version 1 replay, stored unknown version, caller unknown version, config compile | `tests/Feature/OperationFingerprintVersionTest.php` |
| Redaction | `ReceiptDiagnostics` assertions in the retention test |

Extension replay rechecks membership and, after the message is deleted, returns `ExtensionInstanceNotFoundException` without running the handler again.
