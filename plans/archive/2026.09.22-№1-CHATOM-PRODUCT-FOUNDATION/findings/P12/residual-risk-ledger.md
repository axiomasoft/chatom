# P12 residual risk ledger

Candidate `0.5.0`. There are no pending material exceptions blocking plan closure.

| ID | Severity | Surface | Disposition | Evidence |
|:--|:--|:--|:--|:--|
| RR-P05-MEMBERSHIP | high | Concurrent role change and last-owner removal | resolved | PostgreSQL race test returns the declared `unauthorized` / `invalid_intent` outcomes |
| RR-P10-DOCTOR-ATTACH | high | `chatom:doctor` on core+delivery | resolved | optional attachments capability is disabled; doctor exits 0 without requiring its table |
| RR-P07-VUE-THEME | medium | `@chatom/vue` `./theme/*.css` | resolved | export targets `./dist/theme/*.css`; packed consumer resolves both theme CSS files |
| RR-P11-DOCS-010 | medium | Executable docs claims | resolved | claim manifest and consistency check use the P12 `0.5.0` receipts |
| RR-P09-DIRTY | medium | Candidate built from a dirty worktree | resolved for candidate identity | each manifest package records source and listing hashes; the gate compares them with current source and archives |
| RR-SBOM | low | Supply chain | accepted as absent | local freeze has no SBOM, attestation, signing, or publication claim |

No no-waiver class is present. Any later source, archive, lockfile, generated-contract, or migration change must follow the rerun map before publication.
