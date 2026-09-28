# P04.3 execution

Every product exception now carries a string errorCode(), a transport-neutral ErrorCategory and guarded scalar context. Core owns 42 codes; attachments, voice-message and forum own four prefixed companion codes. ErrorRegistry and the legacy plugin error-code interface are removed. The HTTP layer has one category/status map. All existing 38 core code/status pairs are unchanged (`status-parity.json`); the four new core codes have their declared categories.

## Implementation and scoped repairs

- Classify the exception hierarchy, ErrorCode, ErrorCategory and companion code enums as Api. Add InvalidCommandException for P04.2. Keep configuration exception inheritance and existing typed diagnostic properties/getters. Fixed-code exceptions use explicit factories; typed diagnostic constructors initialize the root identity directly.
- Remove transition outcome and receiptCode properties from exception API. Transition factories accept a string outcome, rejecting successful/non-error outcomes with LogicException. The design sample's Internal enum parameter would violate R5 after relocation; string input preserves the mandatory public boundary. ReceiptContentionException::fromQuery takes Throwable and examines QueryException internally, preserving the cause without a framework type in the public signature.
- Move all six transition enums using the P03 relayout tool and `../P04-design/relayout-P04.3.csv`. Rector's generated broad package scan entered installed vendor symlink cycles; relocation and reference updates completed through relayout's relocate/strings stages. Its final verify passes.
- Migrate all exception callers, the controller's dynamic authorization factory and executable testkit actors. Forum uses public error identity, including is(ErrorCode), and no longer imports the Internal transition enum. The attachments pipeline now throws AttachmentsDisabledException for a disabled installed companion.
- Preserve the context guard. A private mixed-value checker keeps runtime validation effective while avoiding PHPStan's assumption that the public PHPDoc already guarantees scalar values. Adopt the required typed constants and non-static helper from Rector.
- Repair the manifest collector's package ownership when the repository's parent directory is also called packages. The source-directory-anchored match and a regression test identify core/voice-message correctly. Regenerate all managed manifests.
- Synchronize the TS union and error docs. Correct the obsolete class-name fallback documentation and the documented unknown_space status to its existing 404. New human wording uses the approved voice-message glossary term.

## Golden and acceptance evidence

The previous committed Golden corpus did not contain either attachment failure code. Freeze two NEW failure fixtures through the previous committed renderer (`baseline-source-ref.txt`, `baseline-error-fixtures.php`, `baseline-error-fixtures.log`), then apply only the two authorized rename-map values. All existing REST/event/schema/manifest fixture bytes are unchanged. No golden update/overwrite was used. New Golden tests pin the two mapped responses.

D45 corrects the broad token grep without changing public behavior: the five pre-existing PLAN3.P08.3 absent-companion reason lines remain byte-exact. `check-error-code-residue.py` forbids every additional old identity/interface/registry occurrence. The original finished design and GREEN audit are rebound only to this single nonmaterial acceptance correction, under the continuing D38 technical-choice delegation; no new independent audit is claimed. See `acceptance-bookkeeping-rebind.json` and `original-P04.3.md`.

## Validation

- Composer check: Pint, PHPStan and Rector GREEN; 626 passed, 4 driver-specific skips, 4062 assertions.
- Package suites: 1246 passed, 31 driver-specific skips, 5242 assertions; all package dependency analysers GREEN.
- Golden: 84 passed, 1 driver-specific skip, 1330 assertions. Rename-map apply/check GREEN.
- Affected HTTP/identity tests: 64 passed. Explicit ErrorCodes/ApiClassification checks GREEN. API baseline shrinks from 734 to 644, with no new violations and no R2 exceptions/ErrorCode/transition-enum rows.
- Manifest generator and --check GREEN; docs claim gate GREEN (15 claims, 327 fences). Node 24/pnpm 12 recursive typecheck/test/build GREEN.
- Review light: same-session self-check against P04.3, status parity, manifest/baseline/golden deltas and affected tests. No independent review was required by this item.

Tests run serially on PHP 8.4 with the repository's APP_ENV=testing/SQLite :memory: harness. No external database is used. Server-driver concurrency tests retain their recorded skips. Unrelated `findings/P01-P02-grok-audit.md` remains owner work and is excluded from this commit.
