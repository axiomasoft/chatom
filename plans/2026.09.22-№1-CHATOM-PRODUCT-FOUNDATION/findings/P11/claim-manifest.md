# P11.1 claim manifest

Human projection of `tests/Consumers/Docs/claim-manifest.json`
(sha256 `a6e858cfdc7594c7ac606bdb6758bdba518c8a1f0385291d4ae2c4efe2b61035`).
API-reference inputs: `tests/Consumers/Docs/api-reference-inputs.json`
(sha256 `29f0677d2ee6284cb6bb412b6556b0b12e185e442e476af6895df9ac1b9ac253`).

The JSON file is the contract. This page must not add a second inventory.

## Current claims

Each row names a packed archive and a green P09 receipt. Path repositories are
not the proof.

| ID | Kind | Artifact | Receipt | Assertion |
|:--|:--|:--|:--|:--|
| `INST-ENGINE-REQUIRE` | install | `axioma-studio/chatom` | `cell-php84-l13-sqlite-core` | composer-package-name |
| `INST-FULL-REQUIRE` | install | `axioma-studio/chatom-full` | `cell-php84-l13-sqlite-batteries` | composer-package-name |
| `INST-FORUM-REQUIRE` | install | `chatom/forum` | `cell-php84-l13-sqlite-forum` | composer-package-name |
| `INST-PROVIDER-DISCOVERY` | install | `axioma-studio/chatom` | `cell-php84-l13-sqlite-core` | provider-discovered |
| `EXT-CHATABLE` | extension | `axioma-studio/chatom` | `cell-php84-l13-sqlite-core` | snapshot-contract-methods |
| `API-FACADE-CORE` | API | `axioma-studio/chatom` | `cell-php84-l13-sqlite-core` | snapshot-facade-methods |
| `API-ERROR-BODY` | API | `axioma-studio/chatom` | `cell-php84-l13-sqlite-core` | error-schema-required |
| `API-EVENT-CREATED` | API | `axioma-studio/chatom` | `cell-php84-l13-sqlite-core` | webhook-event-wire-key |
| `REC-DOCTOR` | recovery | `axioma-studio/chatom` | `cell-php84-l13-sqlite-core` | snapshot-command |
| `REC-REPAIR-DRY` | recovery | `axioma-studio/chatom` | `cell-php84-l13-sqlite-core` | repair-dry-run-default |
| `UPG-NAMING-RETAIN` | upgrade | `axioma-studio/chatom` | `cell-php84-l13-sqlite-core` | naming-retain-doc |

## Illustrative / target / historical

| ID | Class | Why it is not current |
|:--|:--|:--|
| `EXT-CHATABLE-SNIPPET` | illustrative | `App\Models\User` example is partial; methods are `EXT-CHATABLE` |
| `QS-SEND-TOUR` | illustrative | Quick-start tour executes in P11.2, not by running every fence here |
| `ARCH-CHATOM-CORE-NAME` | historical | `axioma-studio/chatom-core` is not an install name (D24) |
| `REL-RELAY-AS-CORE` | target | `chatom:relay` belongs to packed delivery, not engine-only |

## RED (return to owner, do not relabel)

| ID | Owner | Returns to | Reason |
|:--|:--|:--|:--|
| `DOC-CORE-MIGRATION-TABLES` | P11.4 | P09 | Current install prose lists engine tables only. Packed P09 cells may still ship companion tables |
| `DOC-RELAY-CORE-OPERATOR` | P11.4 | P09 | Webhooks page is historical; packed engine zip may still disagree |

## UX01–UX07

| ID | Destination | Evidence |
|:--|:--|:--|
| UX01 | P11.2 | P09 `CORE-ABSENCE`, `tests/Feature/CoreOnlyBootTest.php` |
| UX02 | P11.3 | P07 `client-contract.md` |
| UX03 | P11.2 P11.3 | P03 isolation, P08 downstream |
| UX04 | P11.3 | P08 forum/poll integrity |
| UX05 | P11.2 | P09 `public-internal-map.md` |
| UX06 | P11.4 | P06/P10 + `docs/guide/diagnosis.md` / `recovery.md` |
| UX07 | P11.4 P12 | P09 upgrade matrix, `docs/upgrade/p09-naming.md`, `docs/upgrade/packed-extraction.md` |
