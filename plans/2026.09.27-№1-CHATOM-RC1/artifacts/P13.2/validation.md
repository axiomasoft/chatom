# P13.2 validation

Route: anthropic/claude-sonnet-5-5/high. PHP 8.4.

| Check | Command | Result |
|:--|:--|:--|
| V1 | pages exist, non-empty, each has `<!-- source: -->` | exit 0 |
| V2 | no plan references in the scoped docs | exit 0 |
| V3 | `php8.4 "$(command -v composer)" docs:check` | exit 0 (sync, commands, api reference, config-schema, pipelines, data-model, error-codes, contracts, claim gate, negatives) |
| V4 | `cd docs && npm run docs:build` | exit 0, "build complete in 17.03s" |

## Facts corrected while writing

- `docs/getting-started/quick-start.md`: the warning that the PHP service does not authorize `member.add` was wrong; `core.authorize-membership` runs before and under the lock.
- `docs/getting-started/introduction.md`: removed the nonexistent `chatom-delivery`, the "no bundled UI" claim and the PHP/Laravel versions (now from `docs/support-matrix.json`).

## Stale outside this item's scope (not changed)

- `docs/reference/scale-contract.md`: scale levels name `chatom-delivery` and `chatom-push`, which are not packages; the pagination section says a larger `limit` is clamped, but REST rejects it with `validation_failed` (the PHP API clamps). Owner: P13.4.
- `docs/concepts/members-and-grants.md` names internal classes (`Pipeline\Pipes\AuthorizeSender`) that no longer exist; the symbol gate does not flag them because they sit in prose without the `Chatom\` prefix.
- `tests/Consumers/Docs/claim-manifest.json` notes still cite phase numbers (tests directory, outside V2).
