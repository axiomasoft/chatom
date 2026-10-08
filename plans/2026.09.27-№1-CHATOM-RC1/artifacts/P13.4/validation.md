# P13.4 validation

| Check | Command | Result |
|:--|:--|:--|
| V1 | `php8.4 vendor/bin/pest tests/Arch/PackageDocsTest.php tests/Consumers/Docs` | exit 0; 18 passed; PackageDocsTest dataset has 11 rows |
| V2 | `php8.4 scripts/docs-claim-gate.php && ... negative` | exit 0; 410 fences, 14 claims; negative includes `plan-reference.md` |
| V3 | `php8.4 "$(command -v composer)" docs:check` | exit 0, includes `generate-compatibility.php --check` |
| V4 | changelog-slice forum + `planning/` removed + no `planning/` hits | exit 0 |
| V5 | `cd docs && npm run docs:build` | exit 0 |
| V6 | `php8.4 vendor/bin/pint --test scripts tests/Arch tests/Consumers` | exit 1 at baseline (verified with `git stash`): intentionally malformed fixtures `tests/Arch/fixtures/config/packages/{demo/src/Bad.php,demo/src/GoodProvider.php,testkit/src/Writes.php}`. Every file touched by this item passes `pint --test`. |
| V7 | phase-section grep over CHANGELOG.md / UPGRADING.md | exit 0 |

## Negative controls

- PackageDocsTest: `packages/poll/README.md` moved away → 1 failed (poll row, `'' starts with "# axiomasoft/chatom-poll`), 10 passed; restored → 11 passed.
- Plan-reference gate: `tests/Consumers/Docs/fixtures/negatives/plan-reference.md` (`Fixed in P12.15.`) detected as `plan reference`.

## Notes

- `packages/webhooks/docs/outbox-and-relay.md` is already a current page (`release_truth: current`, owns relay, redrive and egress profile); it was kept in place to avoid rewriting ~20 inbound links, and `index.md` gained a commands table. Claim `REL-RELAY-AS-CORE` stays.
- `attachments-and-search.md` split: search moved to `packages/search/docs/index.md`; the rest is `packages/attachments/docs/attachments.md`. Inbound links and `tests/Arch/glossary-forbidden.json` paths updated.
- `docs/reference/data-model.md` gained two Query-to-index rows for poll; generator `--check` passes.
- No Query-to-index rows for presence and search: they own no tables.
