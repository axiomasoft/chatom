# P00.3 compatibility mode

Evidence id: `E30`
Selected mode: `migration/deprecation`
Not selected: `zero-legacy`

This is the contract P01, P07, P09, P11, and P12 use until a later finding reopens it.
Facts are in `findings/P00/release-consumer-evidence.md`. This file does not change
`docs/reference/semver-policy.md` and does not add aliases or adapters.

## Rule applied

From `phases/P00/P00.3.md`:

- Choose `migration/deprecation` when any external use is observed, or when absence of use cannot
  be positively established.
- Choose `zero-legacy` only when every release channel is unpublished and the owner confirms that
  no private consumer exists.

`plan.md` binds the same conservative reading: a missing external signal stays unknown, and a
registry miss is not proof that no install exists. D02 forbids choosing either aliases or a
breaking rewrite from an empty local tag list.

## Why this mode

1. Packagist metadata for `axioma-studio/chatom`, `chatom/forum`, `chatom/poll`, and `chatom/voice`
   returned not-found. The npm registry for `@chatom/client`, `@chatom/vue`, `@chatom/poll`,
   `@chatom/voice`, `@chatom/forum`, `@chatom/react`, and `@chatom/widget` returned not-found.
   Those rows are `no-public-record`.
2. `git ls-remote --tags origin` advertised no tags. Unauthenticated GitHub REST for the
   repository, tags, releases, and branches returned 404 while git could read `refs/heads/main`.
   That 404 is `inaccessible`, not an empty release list.
3. GitHub Packages routes for the user and org, composer and npm, returned 401. Those channels
   are `inaccessible`.
4. No dependents list was returned. Download routes that answered did so because the package name
   was not found. That is not a count of installs.
5. Private-consumer status is `unknown`. The owner sentence in the 2026-07-26 brief is a historical
   archive claim. It is not a current confirmation.

External use was not observed. Absence was not positively established. The rule therefore selects
`migration/deprecation`. `zero-legacy` is unavailable while any channel is inaccessible or private
use is unknown.

## Obligations for later phases

- Public PHP and TypeScript surfaces, wire formats, migrations, package names, and exported client
  APIs remain SemVer surfaces.
- An incompatible removal follows `docs/reference/semver-policy.md`: announce it, keep at least one
  MINOR between announcement and removal, and remove only in a MAJOR. Before `1.0.0`, a breaking
  change is `0.y+1.0`.
- Do not treat the tree as free of consumers because the registries returned not-found.
- Do not invent aliases in this decision. A later phase that changes a surface plans the
  deprecation or migration step in its own item.
- Do not publish, tag, or rewrite history from this mode.

## Reopen

Switch the mode to `zero-legacy` only when one later finding records every condition below.
Until then the mode stays `migration/deprecation`.

1. A new durable owner message, dated after this finding, states that no private consumer
   installation exists.
2. `git ls-remote --tags origin` still advertises no tags, and an authenticated
   `GET /repos/axiomasoft/chatom/releases` returns HTTP 200 with an empty list, not 404.
3. Authenticated GitHub Packages lists for the user and org, composer and npm, return HTTP 200
   with no package under these identities, not 401.
4. The four Packagist metadata URLs and the seven npm registry URLs in the evidence file still
   return not-found.
5. No source returns a published version, dependent, or install identity for these names.

If any later observation finds a published version or an external dependent, `zero-legacy` stays
closed and this mode remains `migration/deprecation`.
