# Author round2 evidence

Only design remediation; no audit-green and no product execution. Report: ../../findings/06-design-remediation.md.

Reproduce DB proofs from repository root: `bash plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts/design-remediation-2026-09-27-round2/run-proofs.sh`.
The script uses canonical P01 PHP84/preflight functions, creates its own network/containers/test databases and cleans up only collected IDs.
Environment identity, actual versions, refusals, full journal row hashes: wrapper-*, schema-*, fk-* logs.
PHP85/PG18/MySQL9.7 are future execution commitments, not measured here.

Historical trees are byte-bound by historical-sha256.json. Current design code is bound by authored-code-sha256.json
and its digest in normative examples. Original round1 manifest is never edited.
finalize-*.json / final-checks.json record finished design fingerprint; verify-plan.py validates runtime Routing,
32 admissions/47 items once, required B07-C, no execution starts, history preservation, manifest and own cleanup.
Attempt logs document resolved fixture setup failures. PHP/Pest product suites, PHPStan/Rector and CI were not run.
