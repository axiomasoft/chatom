# P03.5 capability diagnostics receipt

**Item:** P03.5  
**Date:** 2026-09-23  
**Affirms:** D01, D05, N11, CH-301 (contract), CH-104

## Snapshot

`CapabilityCompiler` derives per-panel posture from the compiled generation only:
panel feature flags plus configured model classes and registered stateful
extension kinds. The result lives on `RuntimeDefinitions::capabilities` and is
bound as `CapabilityRegistry`.

| Capability | Disabled | Enabled | Misconfigured |
|:--|:--|:--|:--|
| `attachments` | panel `attachments` feature off | feature on and `models.attachment` resolves | feature on but model missing |
| `reactions` | feature off | feature on and `models.reaction` resolves | feature on but model missing |
| `pins` | feature off | feature on and `models.pin` resolves | feature on but model missing |
| `extension_child_storage` | no stateful extension kinds | stateful kind with Eloquent model | stateful kind without model |

Misconfigured panels fail closed at compile time (`InvalidConfigurationException`).

## Read/write guards

| Path | Guard |
|:--|:--|
| `EloquentMessageRepository::getHistory` | `allowsRead(attachments)` before `with('attachments')` |
| `DatabaseSearchDriver::search` | same |
| `MessageExtensionResolver::loadChildState` | `allowsRead(extension_child_storage)` |
| `ValidateAttachments` / `PersistAttachments` | `allowsWrite(attachments)` |

Unknown extension nodes on read keep node snapshot data (render-safe). Unknown
extension actions remain fail-closed through existing write validators.

## Diagnostics (CH-301 contract)

`ConfigurationDiagnostics::collect()` returns stable rows:

| Code | Severity | When |
|:--|:--|:--|
| `CAP-ATT-001` | error | attachments misconfigured |
| `CAP-REA-001` | error | reactions misconfigured |
| `CAP-PIN-001` | error | pins misconfigured |
| `CAP-EXT-001` | error | extension child storage misconfigured |
| `CAP-ATT-010` | info | attachments disabled |
| `CAP-EXT-010` | info | extension child storage disabled |

No I/O; safe under config cache.

## Evidence

| Obligation | Proof |
|:--|:--|
| N11 | `tests/Feature/CoreOnlyCapabilityTest.php` — nonempty history without attachment table query |
| CH-104 / matrix | `tests/Feature/OptionalCapabilityMatrixTest.php` |
| Regression | `tests/Feature/MessageRepositoriesTest.php`, `tests/Feature/AttachmentUploadTest.php` (capability registry rebound with panel swaps) |

Digest includes a `capabilities` section so posture changes bump the definition generation.
