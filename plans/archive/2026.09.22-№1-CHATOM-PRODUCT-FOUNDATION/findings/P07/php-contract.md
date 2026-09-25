# P07.2 PHP public contract

Transport-neutral caller and implementer alignment after D22.
Live HEAD at close is recorded in the journal. Compatibility mode remains
`migration/deprecation`.

## Owner split

| Surface | Owner | Notes |
|:--|:--|:--|
| PHP caller | Facade `Chatom\Facades\Chatom` + `Chatom\Chatom` | Services stay concrete `final readonly` orchestrators |
| PHP implementer | `Chatom\Contracts\**` | Repositories/drivers/extension seams; not facade proxies |
| Domain error identity | `Chatom\Enums\Errors\ErrorCode` via `ChatomException::errorCode()` | Independent of FQCN and human `message` |
| Operation outcomes | Existing `*TransitionCode` / `ReceiptCode` + `*TransitionResult` | Discriminated strings; HTTP status is P07.3 |
| Expected revision | `int` on mutation commands (`EditMessageData`, delete/update/role) | Same clock as D14; not `If-Match` |
| Wire schemas | JSON Schema 2020-12 (P07.3) | PHP does not own HTTP field shapes |

PHP callers go through the application operation. Transports may validate
shape; they cannot bypass authorization, pipeline stages, or revision CAS.

## Stable error identity

`ErrorRegistry` maps each `ChatomException` to an `ErrorCode` literal with
`instanceof`, not `class_basename`. A subclass rename keeps the ancestor's
code (CH-103). Outcome-bearing exceptions (`*TransitionException`,
`ReceiptConflictException`) emit the product outcome (`stale_revision`,
`invalid_intent`, `fingerprint_mismatch`, `fingerprint_version`).

The previous class-basename renderer is the compatibility adapter. Removal
trigger: P07.3 HTTP contract, once status mapping (412 vs 409) reads this
registry. Envelope stays `{error, message}` with optional `reason`.

## Outcomes per family

| Family | Success codes | Rejection codes (errors) |
|:--|:--|:--|
| `message.send` | `created`, `replayed` (`SendMessageResult`) | `fingerprint_mismatch`, `fingerprint_version`, `message_rejected` |
| `message.edit` / `message.delete` | `created`, `unchanged` | `stale_revision`, `invalid_intent`, `action_not_allowed` |
| channel / membership / reaction / pin | `created`, `unchanged` | `stale_revision`, `invalid_intent`, `unauthorized`, `frozen` |

Existing service return types (`Message`, `Channel`) stay. Rejection is still
thrown so HTTP, jobs, and PHP share one path. Do not infer HTTP status from
these strings.

## Identities, enums, null

Public DTO ids (`channelId`, mention ids, optional reply/parent/client keys)
are strings. `Chatable::getChatomId()` remains `int|string` for implementer
compatibility; callers stringify at the boundary.

Closed core enums (`MessageType`, `MemberRole`, `DeleteScope`, …) stay backed
and closed. Extension `kind` and document node `type` stay namespaced strings
and are not folded into core enums.

Omitted optionals stay `null` on PHP commands (`EditMessageData::extraData`,
`SendMessageData::content`). That is not the HTTP PATCH omitted/null rule
(P07.3).

## Optional capabilities

`CapabilityRegistry::requireEnabled()` throws `CapabilityAbsentException`
(`capability_absent`) when the compiled state is not writable. Feature-off
attachments keep `attachments_disabled` at the owning upload path. Absence is
never a missing class or a query against a missing table (N11 / P03.5).

## Facade parity

Manager public proxies and facade `@method` lines match, including `pins()`.
`typing()` / `presence()` remain on the live core facade. Docs that move them
to a companion (`MissingChatomPackageException`) are docs-ahead P09 under
`migration/deprecation`; this item does not remove them.

## Snapshot classification (D22 / P00)

| Delta | Class |
|:--|:--|
| `ErrorCode` enum + `CapabilityAbsentException` | `additive` |
| Facade `@method pins()` matching existing manager method | `none` / already live behaviour |
| HTTP `error` for transition/receipt exceptions becomes outcome literal | `behavioural` (D13); values for named exceptions unchanged |
| `SendMessageData` stores mention ids as strings | `none` for JSON (already strings on HTTP); PHP int mention is coerced |
| class-basename fallback removed | `behavioural`; adapter removal is P07.3 completeness |

## Parity

PHP `MessageService`, HTTP controllers, and a queued job that calls the same
service produce the same outcome and `ErrorCode` for send and stale edit.
Invalid `MessageType` cannot be constructed in PHP; HTTP rejects it with 422
validation before the operation. No send CLI exists; `chatom:relay` is delivery,
not a second command path.

## Must not infer

| Row | False reading | Actual |
|:--|:--|:--|
| CODE-NOT-STATUS | `stale_revision` is HTTP 412 | Status is P07.3 (D14) |
| FQCN-NOT-CODE | Catching `MessageTransitionException` is the public identity | `errorCode()` is |
| DISABLED-NOT-ABSENT | `attachments_disabled` means the companion is missing | That code is feature-off; `capability_absent` is compiled absence |
| TYPING-NOT-CORE | Docs already dropped `typing()`/`presence()` | Live facade still proxies them until P09 |
