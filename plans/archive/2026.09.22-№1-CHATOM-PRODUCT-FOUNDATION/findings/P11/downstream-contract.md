# P11 downstream documentation contract

What P12 may rely on from P11, and what it must not infer.

Change control: a different product meaning needs a decision and a delta row here.

## Artifact digests (current receipts)

| Receipt | Digests to bind |
|:--|:--|
| `tests/Consumers/Laravel/receipts/laravel-comments-php84-l13-sqlite.json` | `axioma-studio-chatom-0.1.0.zip` = `06525a200c9d86a54c62d036b2d436c89af50df4c96ec5fc5706589d9a2320bd` (`p09_core_match: true`; source SHA also matches) |
| `tests/Consumers/TypeScript/receipts/typescript-forum-npm-pack.json` | `chatom-client-0.0.0.tgz` = `248cd3afdaf5f366c2ef6ea3deadfa8d372f578bda33417506320cc231ab240f`; `chatom-forum-0.0.0.tgz` = `e1613e557102b0747464122addd48aeba39ad4d304b334114fba0fdd02ee410f` |
| Claim-gate P09 cells | Paths in `tests/Consumers/Docs/claim-manifest.json` (`cell-php84-l13-sqlite-core` / `batteries` / `forum`); core bytes match the live comments zip |

Generated export inventory: `docs/reference/generated/public-exports.json` from `api-reference-inputs.json`.

## Limitations

- P09.2 extraction files are present in the worktree; candidate publication and split-repository proof remain P12.
- Packed core smoke checks `chatom:doctor` and `chatom:repair`; the archive has neither companion migrations nor `chatom:relay`.
- `DOC-CORE-MIGRATION-TABLES` and `DOC-RELAY-CORE-OPERATOR` are resolved against current packed bytes.
- `@chatom/forum` `./vue` subpath is not UX04 packed proof.
- No Packagist/npm publication, tags, or split-repository proof.

## Rerun

| Change | What to rerun |
|:--|:--|
| Docs claim / fence / glossary / cookbook | `composer test:docs-claims`, `tests/Consumers/Docs` |
| P07 snapshot or package.json exports | `php scripts/generate-api-reference.php`, `GeneratedApiReferenceTest` |
| Engine zip bytes | P09 consumer matrix **and** P11.2 if comments still pin that zip |
| Client/forum tarball bytes | P11.3 harness (`CHATOM_PACKED_TS=1` / `composer test:typescript-consumer`) |
| Doctor/repair/redrive behaviour | P10 tests; then packed command snapshots before promoting `REC-*` as packed-zip current |

## Must not infer

P12 must not treat VitePress HTML, this evidence index, or a green root Pest run as a substitute for candidate archive hashes. Release qualification still installs **the candidate bytes**.
