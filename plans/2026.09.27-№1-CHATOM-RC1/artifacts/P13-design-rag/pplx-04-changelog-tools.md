# pplx-04 — per-package changelog tooling
- Date: 2026-10-08 · Tool: perplexity-web search
- Query: "per-package CHANGELOG in a PHP+npm monorepo from conventional commits: git-cliff --include-path vs release-please manifest vs changesets, which supports path-scoped changelog slices without publishing"

## Answer (verbatim table)
| Requirement | git-cliff | Release Please manifest | Changesets |
| Input is Conventional Commits | Yes; configurable | Yes | Not natively; contributors supply changesets |
| Select changes by filesystem path | Yes: --include-path / --exclude-path globs | Yes: package directories | Recorded in changesets |
| Separate CHANGELOG.md per package | Run once per package | Native manifest | Written per package by `changeset version` |
| No npm/Packagist publication | Yes | Yes (does not publish) | Yes; version and publish separate |
| No version bumps/release machinery | Fits directly | Not its normal model (release PRs bump versions) | Not its normal model |
| Mixed PHP + npm | language-independent | multiple strategies | npm-oriented |

## Repository fact (RAG:—)
`git log`: 524 commits, 502 conventional; scopes are mostly plan scopes (`plan`, `chatom-rc1`) not package
names → slicing must be by path, not by scope. `git-cliff` is not installed on the host.
