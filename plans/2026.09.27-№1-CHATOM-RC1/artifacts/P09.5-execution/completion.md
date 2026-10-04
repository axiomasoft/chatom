# P09.5 implementation and validation

Executor: grok/grok-4.7/high. Durable run 7ad87ee9894f24f54215754e0c2dad5651e5298bd38bb18a0ed220270ff2a75d. Required route was implementation/medium; the session route is frontier/high and was recorded as over at prepare. Review mode for this item is none. P09.6 is the combined read-only review and is not executed in this session.

Seeded property tests cover egress URL parsing and document-limit boundaries. CI job `security` runs the root lockfile audit, the per-package audit, the production pnpm audit, and gitleaks v8.24.2. Dependabot covers the root and each package composer manifest, root npm, and GitHub Actions. `SECURITY.md` and `docs/advanced/security.md` describe the pre-1.0 support line (`1.0.0-rc.1`), PHP 8.4/8.5, Laravel 12/13, and the phase security model.

## Completion notes

- Fuzz seed `20261003` allowed `https://example.com/hook` plus a raw NUL. `WebhookEgress::parse` now denies a raw `\0` as `url_ambiguous`, next to the existing `%00` check. The non-generated regression is `it('denies the raw NUL EgressFuzz found in a URL')` in `tests/Integration/Security/EgressFuzzTest.php`.
- `scripts/audit-packages.sh` passes `--no-plugins` to both `composer install` and `composer audit`. `packages/full` has no `allow-plugins` entry, and its require-dev testkit pulls Pest, so a normal Composer command aborts before the advisory check. No dependency was updated. Stale-lock warnings on attachments, broadcasting, core, and webhooks stayed warnings.
- gitleaks v8.24.2 ignores `[[allowlists]]` and reads one `[allowlist]`. Before that allowlist, one redacted scan reported 220 `generic-api-key` hits and zero hits under `src/`, `config/`, or `docs/`: 210 in `plans/2026.09.26-№1-CHATOM-STABLE-API/artifacts`, 6 in this plan's artifacts, and 4 in root `composer.json` (script names `api-manifest`, `api-classification`, `api-snapshot` and their command strings). Those are path digests and public image-inspect `GPG_KEYS=` blocks, not credentials. The allowlist adds `(^|/)plans/` and `^composer.json$` beside the two test-canary regexes. It does not cover `src/`, `config/`, or `docs/`. The official command then reported `no leaks found` over 450 commits.
- Root `composer check` wraps Pest and the default Composer process timeout is 300 seconds. The suite runs about 345 seconds, so the local confirming run used `COMPOSER_PROCESS_TIMEOUT=900`. `composer.json` was not given a `process-timeout`. CI invokes root Pest directly (`php vendor/bin/pest`), so that timeout does not apply there. `composer check` does not include `test:docs-claims` or the VitePress build; both were run separately and exited 0.
- Glossary rule G09 forbids bare `voice`. The security page says `voice-message`.
- `.github/dependabot.yml` moved from `omitted` to `present` in `tests/Consumers/Docs/governance-inventory.json` because this item creates the file. CLA, DCO, FUNDING, and CODEOWNERS stay omitted.

write-site: pre_mutation: allow · pre_final: allow

## Verified checks

- Default fuzz: 601 passed, 608 assertions, 66.88s, seed 1791093210. `checks/fuzz-default.log`.
- Egress fuzz at 2000 cases: 2001 passed (2000 generated plus the NUL regression), 2158 assertions, 246.02s, seed 1791093288. `checks/fuzz-egress-2000.log`.
- `composer audit --locked`: exit 0. `checks/composer-audit.log`.
- `bash scripts/audit-packages.sh`: exit 0, 11 packages, no advisories. `checks/audit-packages.log`.
- `pnpm audit --prod --audit-level high`: exit 0, no known vulnerabilities. `checks/pnpm-audit.log`.
- gitleaks v8.24.2 `git --redact`: exit 0, no leaks found, 450 commits. `checks/gitleaks.log`.
- YAML parse of `ci.yml` and `dependabot.yml`: exit 0. `checks/yaml.log`.
- `composer test:docs-claims`: exit 0. `checks/docs-claims.log`.
- `npm --prefix docs run docs:build`: exit 0. `checks/docs-build.log`.
- Webhooks `EgressProfileTest`: 62 passed, 113 assertions. `checks/webhooks-egress.log`.
- Glossary and governance inventory: 3 passed, 37 assertions. `checks/docs-gates.log`.
- `COMPOSER_PROCESS_TIMEOUT=900 composer check`: exit 0. Pint, PHPStan, Rector, generated checks, and Pest: 37 skipped, 2274 passed, 7262 assertions, 342.28s, seed 1791094757. `checks/composer-check.log`.

Unrelated dirty plan files, archive renames, generated Claude files, and the `.gitignore` line for `.grok/config.toml` belong to the owner and stay unstaged. No push, tag, or release.
