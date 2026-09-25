# P12.4 release evidence manifest

Candidate `0.5.0`. Digest source: `findings/P12/SHA256SUMS` and `candidate-manifest.json`. Historical receipts are not substituted for current candidate proof.

| Claim | Digest | Evidence | Disposition |
|:--|:--|:--|:--|
| PHP/npm artifacts are `0.5.0` | `SHA256SUMS` | `candidate-manifest.md`; `scripts/p12-candidate-gate.php` | green |
| Packed install, exports, upgrade, mixed version | engine `b8a323f7…` | `artifact-compatibility-evidence.md`; `upgrade-recovery-evidence.md` | green |
| Security negatives and races | same engine bytes | `behavioral-gate-evidence.md` | green |
| Doctor, repair, redrive, restore | engine `b8a323f7…`, delivery `e9c9afee…` | `operations-recovery-evidence.md`; operations receipt | green |
| Query/load budgets | same engine bytes | `behavioral-gate-evidence.md`; `findings/P10/performance-evidence.md` | green; no new SLO |
| Docs commands | P12 `0.5.0` receipts | `behavioral-gate-evidence.md`; docs claim manifest | green |
| Support boundary | PHP `^8.3`, Laravel `^11\|^12\|^13`, MySQL unsupported | `candidate-manifest.md` | unchanged |
| Provenance | none | `candidate-manifest.md` | SBOM and attestation explicitly absent |
| Publish | none | this packet | not authorized |

`1.0.0` is out of scope.
