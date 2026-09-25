# P00.3 release and consumer evidence

Evidence id: `E30`
Observation window: `2026-09-23T03:37:18Z`–`2026-09-23T03:45:43Z`
Execution HEAD: `7f4c6b1213c1f4b02802bd6a4e92ca0bf693fc0c`
P00.1 fixed baseline: `f87659ffcadb869dc8770ea1045f39c535e3c05c`
Remote `refs/heads/main`: `00302acc3f5f19472789d2eaec13101b48d28e87`

Queries are read-only (`git ls-remote`, HTTP GET). No tag, push, release, or registry write was sent.
Publishable identities are the four PHP libraries and seven `@chatom/*` clients from
`findings/P00/package-support-matrix.md`. `axioma-studio/chatom-monorepo`, `@chatom/clients`, and
`playground` are not publishable and are not registry identities here.

Classes: `published`, `consumer-observed`, `no-public-record`, `inaccessible`, `owner-confirmed-none`.
`RAG:—` is repository-local. `RAG:✅` is an official response with URL and UTC time. A failed call
that was not retried successfully stays `[UNVERIFIED]`. A later successful retry replaces the
transient failure. Empty registry results are `no-public-record`. They are not a user count.

## Baseline comparison

| Fact | Evidence | Class |
|:--|:--|:--|
| Local tags | `git tag --list` returned no names before the remote queries | `RAG:—` resolved locally |
| Remote heads | `git ls-remote --heads origin` at `2026-09-23T03:37:18Z` returned one line: `00302acc3f5f19472789d2eaec13101b48d28e87 refs/heads/main` | `RAG:✅` |
| Remote tags | `git ls-remote --tags origin` at `2026-09-23T03:37:20Z` returned an empty advertisement | `RAG:✅` |
| Product bytes vs remote main | `git diff --name-only origin/main...HEAD -- packages clients composer.json composer.lock .github docs phpunit.xml phpstan.neon rector.php` is empty | `RAG:—` |
| Commits on `main` ahead of remote | `aa3d2f7`, `f87659f`, `7f4c6b1`, all `docs(plan)` | `RAG:—` |
| Changelog | `CHANGELOG.md` heading is `[Unreleased]`; no version heading is a release | `RAG:—` |

No advertised tag points at the fixed baseline, at HEAD, or at remote `main`. Remote `main` is still
the audit commit from P00.1. HEAD has moved by plan documents only.

## GitHub repository API

Unauthenticated REST. Git protocol can see `refs/heads/main`, so HTTP 404 on these routes is not
proof that the repository is absent. GitHub returns 404 to callers who cannot see a private
repository. These rows are `inaccessible`, not an empty release list.

| API | Observed at | Result | Class |
|:--|:--|:--|:--|
| `GET https://api.github.com/repos/axiomasoft/chatom` | `2026-09-23T03:37:20Z` | 404 `{"message":"Not Found","status":"404"}` | `inaccessible` `RAG:✅` |
| `GET https://api.github.com/repos/axiomasoft/chatom/tags?per_page=100` | `2026-09-23T03:37:21Z` | 404 `Not Found` | `inaccessible` `RAG:✅` |
| `GET https://api.github.com/repos/axiomasoft/chatom/releases?per_page=100` | `2026-09-23T03:45:36Z` | 404 `Not Found` (list-releases) | `inaccessible` `RAG:✅` |
| `GET https://api.github.com/repos/axiomasoft/chatom/branches?per_page=100` | `2026-09-23T03:45:37Z` | 404 `Not Found` | `inaccessible` `RAG:✅` |

Tag reconciliation: the git remote that advertised `refs/heads/main` advertised no tags. The REST
tag and release lists did not return a body that can be counted. Draft or untagged GitHub state
is outside the git advertisement and was not listed. Stars and the dependency graph were not
returned; they stay unknown signals, not identities.

## GitHub Packages

| API | Observed at | Result | Class |
|:--|:--|:--|:--|
| `GET https://api.github.com/users/axiomasoft/packages?package_type=npm&per_page=100` | `2026-09-23T03:45:38Z` | 401 `Requires authentication` | `inaccessible` `RAG:✅` |
| `GET https://api.github.com/users/axiomasoft/packages?package_type=composer&per_page=100` | `2026-09-23T03:38:17Z` | 401 `Requires authentication` | `inaccessible` `RAG:✅` |
| `GET https://api.github.com/orgs/axiomasoft/packages?package_type=npm&per_page=100` | `2026-09-23T03:38:17Z` | 401 `Requires authentication` | `inaccessible` `RAG:✅` |
| `GET https://api.github.com/orgs/axiomasoft/packages?package_type=composer&per_page=100` | `2026-09-23T03:38:18Z` | 401 `Requires authentication` | `inaccessible` `RAG:✅` |

A first call to the user npm route at `2026-09-23T03:38:07Z` failed with DNS `Temporary failure in
name resolution` (`[UNVERIFIED]` for that attempt). The `03:45:38Z` 401 replaces it. No package
name or version list was returned. This is not an empty package inventory.

## Packagist

Exact metadata for each publishable PHP name. Both the Composer v2 mirror and the package API
were queried. Body identifiers only; payloads are not stored.

| Identity | API | Observed at | Result | Class |
|:--|:--|:--|:--|:--|
| `axioma-studio/chatom` | `GET https://repo.packagist.org/p2/axioma-studio/chatom.json` | `2026-09-23T03:38:24Z` | 404 `404 not found, no packages here` | `no-public-record` `RAG:✅` |
| `axioma-studio/chatom` | `GET https://packagist.org/packages/axioma-studio/chatom.json` | `2026-09-23T03:38:25Z` | 404 `Package not found` | `no-public-record` `RAG:✅` |
| `chatom/forum` | `GET https://repo.packagist.org/p2/chatom/forum.json` | `2026-09-23T03:38:26Z` | 404 `404 not found, no packages here` | `no-public-record` `RAG:✅` |
| `chatom/forum` | `GET https://packagist.org/packages/chatom/forum.json` | `2026-09-23T03:38:27Z` | 404 `Package not found` | `no-public-record` `RAG:✅` |
| `chatom/poll` | `GET https://repo.packagist.org/p2/chatom/poll.json` | `2026-09-23T03:45:39Z` | 404 `404 not found, no packages here` | `no-public-record` `RAG:✅` |
| `chatom/poll` | `GET https://packagist.org/packages/chatom/poll.json` | `2026-09-23T03:39:00Z` | 404 `Package not found` | `no-public-record` `RAG:✅` |
| `chatom/voice` | `GET https://repo.packagist.org/p2/chatom/voice.json` | `2026-09-23T03:39:01Z` | 404 `404 not found, no packages here` | `no-public-record` `RAG:✅` |
| `chatom/voice` | `GET https://packagist.org/packages/chatom/voice.json` | `2026-09-23T03:39:07Z` | 404 `Package not found` | `no-public-record` `RAG:✅` |

`chatom/poll` p2 first attempt at `2026-09-23T03:38:28Z` was `Connection refused` (`[UNVERIFIED]`
for that attempt). The `03:45:39Z` 404 replaces it. No version list and no dependents array exists
on a not-found package. That is not a dependent count of zero.

Search signals, not identities:

| API | Observed at | Result | Limitation |
|:--|:--|:--|:--|
| `GET https://packagist.org/search.json?q=chatom&per_page=20` | `2026-09-23T03:38:19Z` | 200, `total` 1206 | First page contains none of the four Composer names. Other rows are unrelated public packages and are not consumers. Page 1 is not a complete name census. `RAG:✅` |
| `GET https://packagist.org/search.json?q=axioma-studio&per_page=20` | `2026-09-23T03:38:21Z` | 200, `total` 0 | Search-index miss for that query. It does not prove that no install exists. `RAG:✅` |

## npm

| Identity | API | Observed at | Result | Class |
|:--|:--|:--|:--|:--|
| `@chatom/client` | `GET https://registry.npmjs.org/@chatom%2fclient` | `2026-09-23T03:39:08Z` | 404 `{"error":"Not found"}` | `no-public-record` `RAG:✅` |
| `@chatom/client` | `GET https://api.npmjs.org/downloads/point/last-month/@chatom%2fclient` | `2026-09-23T03:39:09Z` | 404 `package @chatom/client not found` | signal absent with the name; not a download count `RAG:✅` |
| `@chatom/vue` | `GET https://registry.npmjs.org/@chatom%2fvue` | `2026-09-23T03:39:11Z` | 404 `Not found` | `no-public-record` `RAG:✅` |
| `@chatom/vue` | `GET https://api.npmjs.org/downloads/point/last-month/@chatom%2fvue` | `2026-09-23T03:39:12Z` | 404 `package @chatom/vue not found` | signal absent with the name `RAG:✅` |
| `@chatom/poll` | `GET https://registry.npmjs.org/@chatom%2fpoll` | `2026-09-23T03:39:13Z` | 404 `Not found` | `no-public-record` `RAG:✅` |
| `@chatom/poll` | `GET https://api.npmjs.org/downloads/point/last-month/@chatom%2fpoll` | `2026-09-23T03:45:40Z` | 404 `package @chatom/poll not found` | signal absent with the name `RAG:✅` |
| `@chatom/voice` | `GET https://registry.npmjs.org/@chatom%2fvoice` | `2026-09-23T03:39:24Z` | 404 `Not found` | `no-public-record` `RAG:✅` |
| `@chatom/voice` | `GET https://api.npmjs.org/downloads/point/last-month/@chatom%2fvoice` | `2026-09-23T03:45:41Z` | 404 `package @chatom/voice not found` | signal absent with the name `RAG:✅` |
| `@chatom/forum` | `GET https://registry.npmjs.org/@chatom%2fforum` | `2026-09-23T03:39:36Z` | 404 `Not found` | `no-public-record` `RAG:✅` |
| `@chatom/forum` | `GET https://api.npmjs.org/downloads/point/last-month/@chatom%2fforum` | `2026-09-23T03:45:42Z` | 404 `package @chatom/forum not found` | signal absent with the name `RAG:✅` |
| `@chatom/react` | `GET https://registry.npmjs.org/@chatom%2freact` | `2026-09-23T03:39:47Z` | 404 `Not found` | `no-public-record` `RAG:✅` |
| `@chatom/react` | `GET https://api.npmjs.org/downloads/point/last-month/@chatom%2freact` | `2026-09-23T03:45:43Z` | 404 `package @chatom/react not found` | signal absent with the name `RAG:✅` |
| `@chatom/widget` | `GET https://registry.npmjs.org/@chatom%2fwidget` | `2026-09-23T03:39:58Z` | 404 `Not found` | `no-public-record` `RAG:✅` |
| `@chatom/widget` | `GET https://api.npmjs.org/downloads/point/last-month/@chatom%2fwidget` | `2026-09-23T03:39:59Z` | 404 `package @chatom/widget not found` | signal absent with the name `RAG:✅` |

Download routes for `@chatom/poll`, `@chatom/voice`, `@chatom/forum`, and `@chatom/react` failed
DNS at `2026-09-23T03:39:14Z`, `03:39:26Z`, `03:39:37Z`, and `03:39:48Z` (`[UNVERIFIED]` for those
attempts). The `03:45` 404 responses replace them. No version list was returned. npm does not
expose a complete dependents census on these routes, so no dependent count is claimed.

Scope signal: `GET https://registry.npmjs.org/-/v1/search?text=scope:chatom&size=20` at
`2026-09-23T03:38:22Z` returned 200 with `total` 0 and `objects` length 0. That is an empty search
page for the scope query, not proof that no install exists. `RAG:✅`

## Private consumers and archive claims

| Claim | Source | Status |
|:--|:--|:--|
| Current private installs | No owner message in this session names a private consumer or confirms there is none | `unknown` |
| Owner sentence, 2026-07-26 | `plans/archive/2026.07.26-CHATOM-API-FREEZE/brief/00-brief.md`: «Пакет нигде не используется» | historical archive claim. Not `owner-confirmed-none` for 2026-09-23 |
| Archive tag claim, 2026-07-26 | `plans/archive/2026.07.26-CHATOM-API-FREEZE/brief/01-refinements.md` item 3: no release tags, changelog `[Unreleased]`, zero-legacy window | re-checked only for git tags and local changelog. It does not establish current absence of installs |

No row is `published`, `consumer-observed`, or `owner-confirmed-none`.
