# P12.4 release readiness

**Verdict: qualified.** Candidate `0.5.0` (`dist/p12.1`, engine SHA-256 `b8a323f736cf2c928458ef9660d19bdeacc48532da96bc0b74592a3059034817`) satisfies the declared P12 release-readiness gates.

This verdict is evidence for closing the product-foundation plan. It does not authorize a tag, registry publication, deployment, `1.0.0`, or general availability.

All previously material exceptions are resolved:

| Gate | Result | Evidence |
|:--|:--|:--|
| Concurrent membership transitions | green | PostgreSQL 16 race test: 5 passed, 33 assertions; declared `unauthorized` and `invalid_intent` outcomes returned |
| Optional attachments in doctor | green | packed core+delivery doctor exits 0; attachments are disabled and absent from expected schema |
| Vue theme export | green | `./theme/*.css` resolves to packed `./dist/theme/*.css` |
| Current docs claims | green | claim gate uses P12 `0.5.0` receipts and verifies current candidate source identity |
| Candidate freshness | green | candidate gate verifies archive SHA-256, source SHA-256, and archive-listing SHA-256 |

No no-waiver condition was observed. SBOM and attestation remain explicitly absent and are recorded as a low, accepted limitation of this local candidate freeze.

Publication credentials and registry actions are absent.
