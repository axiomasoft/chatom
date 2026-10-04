# P10.4 review correction

First Grok 4.7/high review (500000 verified context) returned FINDINGS: three.

1. Fixed: generator option is additionalProperties:false. Explicitly generic object maps declare additionalProperties:true at their owning schema; fixed objects no longer gain a global index signature. Envelope and CursorPage composition no longer forcibly reopens the type. WireFields still derives explicit keys without duplicating wire declarations. A compile-time negative control rejects an undeclared ActorRef field.
2. Fixed: both shared message fixtures now contain every Message required field and generate satisfies Message. PHP and TS normalization preserve required null fields, dropping only the unsupported optional deleted_at fixture field. PHP validates the same expected resources against the owner schema, and rejects removal of status. A TypeScript control also rejects missing status.
3. Fixed: the approved public TS inventory replaces removed error body names with Problem/ActorRef/ErrorCode/Envelope/event helpers; generated ts-exports.md and public-exports.json were regenerated, and --check passes.

Affected schema/resource/parity checks, complete workspace builds/typechecks/tests and affected PHP lint/analysis/refactor pass (repair logs adjacent). Successful unchanged runtime tests are reused after the final declaration-only StoredMessage adjustment.

Packet coverage correction: Task does not expand brace/glob Files expressions into snapshot members. The second packet explicitly names every changed/new product file, including the generator and generated/client/schema bytes; no placeholder path is used as evidence for a real file. This changes the review snapshot, not the frozen specification.

The first launch of the second review was stopped before a verdict to fix the negative-control field name colliding with the required old-wire scan. Task archived this attempt as incomplete; no completed review round was reset or consumed. The control now uses an unrelated undeclared property. Final core typecheck passes and the required old-wire scan has zero matches.

The second completed review returned one required-only anyOf finding. The shared transform and generated union were repaired; positive/negative TypeScript controls, workspace builds/typechecks, affected forum tests, generation check and byte equality pass (union-repair.md). No final independent GREEN is claimed. The owner accepted D22: close on corrected findings and current validation, with no further automatic review. The original request is retained unchanged as request.superseded-D22.json, with its hash in owner-amendment.json. Both completed verdicts and the interrupted attempt remain archived. P10.7 retains the separately planned whole-phase review.
