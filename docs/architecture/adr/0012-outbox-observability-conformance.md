# D37: Outbox diagnosis and bounded telemetry (P5.2)

P5.2 implemented operator diagnosis and lifecycle telemetry without recording all additions in the exact ownership and API transition maps. This acceptance correction supplements ADR 0011. It records that existing surface and its ownership; it does not change the phase plan or its reviews.

The amendment is applied to the current maps. Their original inventory digests and baseline manifests remain historical inputs. Earlier amendments, including P2.6-F1, P3.10 and P4.5, retain their rows and candidate hashes. The one-off inventory generators predate those amendments and must not overwrite the current maps.

The eight added types belong to core and remain internal:

| Type under `Chatom\` | Responsibility |
| --- | --- |
| `Outbox\Internal\Console\OutboxCommand` | Validate operator input, report status and require explicit delivery identities before applying redrive. |
| `Outbox\Internal\Console\OutboxStatus` | Read bounded delivery state and plan eligibility without exposing payload, scope or lease tokens. |
| `Telemetry\Internal\Enums\MetricActorKind` | Bound the actor-kind metric label. |
| `Telemetry\Internal\Enums\MetricDeliveryStatus` | Normalize delivery status into a closed metric set. |
| `Telemetry\Internal\Enums\MetricDeliveryError` | Normalize stored diagnostic tokens into bounded delivery-error labels. |
| `Telemetry\Internal\Enums\MetricLease` | Bound lease observations. |
| `Telemetry\Internal\Enums\MetricPhase` | Bound lifecycle phases. |
| `Telemetry\Internal\Services\SignalFields` | Build redacted operation and delivery records separately from metric labels. |

`MetricDeliveryError` corrects the internal name `MetricErrorCode`. It represents telemetry buckets, including `none` and `other`, rather than category-bearing domain errors. The domain error scanner and error-code schema generator keep their existing rules. The enum values, normalization and `error_code` wire key stay identical. Its two runtime callers and its single mutation-inventory path follow the rename; no mutation inventory entry, owner, zone or threshold is removed. Archived consumer receipts retain their original paths and sizes as raw evidence.

The supported additions are the `SignalName::Operation` and `SignalName::DeliveryState` cases and the `Signals::operation()` and `Signals::deliveryState()` methods. Each transition-map member row records its exact candidate value or signature. Existing recorder Implement methods and existing signal values remain unchanged. Negative controls prove that removing a row or changing its candidate fails the API transition gate.

The platform amendment records `chatom:outbox [options] [--] <action>` and the existing additive pipeline listing form `chatom:pipelines [options] [--] [<operation>]`. Status and redrive dry-runs are read-only. Applying redrive still requires explicit stable delivery identities, current eligibility and the captured compatibility contract. The optional pipeline argument preserves invocation with an operation while permitting the implemented listing form. CLI signatures are pinned by the existing platform-value check.

Outbox reports use explicit found, missing and planned row shapes. Database scalar conversion goes through the existing `Values` boundary; updates replace a complete planned row, preserving its required identity and version fields. Public report shapes omit the raw destination and redrive-expiry flag while retaining the existing JSON fields. This corrects PHPStan types without casts over unknown values, assertions, suppressions or configuration changes.

The terminology corrections use actor-ref in Outbox help and reference docs, describe the legacy delivery status without introducing a companion dependency, and rename the package-boundary test variable to `voiceMessage`. No glossary or residue exception is added. The original Sonnet phase review, P5.4 review, archived patches and prior raw logs remain evidence of the states they reviewed.

Validation is limited to affected Outbox/Telemetry PHPStan, the affected architecture gates with their negative controls, relevant outbox behavior tests on SQLite `:memory:`, and Pint on changed PHP. Full acceptance suites remain the coordinator's responsibility. The internal telemetry rename also requires the bounded error-code generator check and mutation-inventory consistency test; neither runs mutation analysis. The additional source path is `Telemetry/Internal/Services/LabelGuard.php`, which directly references the renamed enum. `tests/Arch/mutation-zones.json` follows the same single file rename; `OwnershipNegativeControlsTest` verifies exact inventory membership. The operator regression checks mixed missing and eligible deliveries in dry-run and apply modes, including the text output and public-field redaction.
