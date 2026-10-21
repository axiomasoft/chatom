# Releasing packages

The monorepo is the source of truth. Each package has an independent SemVer version and a
monorepo tag `<slug>/vX.Y.Z`. The initial version is `1.0.0` for every package. Inter-package
Composer requirements use `^1.0`; published manifests must contain neither `self.version`
nor `@dev`. npm publication uses `pnpm publish`, which rewrites workspace dependencies.
See the [pnpm workspace documentation](https://pnpm.io/workspaces#workspace-protocol-workspace).

This page describes owner actions for a future release. Adding these files does not create
repositories, configure credentials, register packages or publish anything. Keep publication
disabled until the owner has approved the release and completed the setup below.

## Split repositories

`split.json` maps each package prefix to a GitHub repository and its root Composer name.
Repositories are read-only mirrors for consumers: all development and pull requests belong
in `axiomasoft/chatom`. The core keeps its existing Composer and npm identities.

| Slug | Composer package | Split repository | npm package |
| --- | --- | --- | --- |
| `core` | `axiomasoft/chatom` | `axiomasoft/chatom-core` | `@axiomasoft/chatom` |
| `attachments` | `axiomasoft/chatom-attachments` | `axiomasoft/chatom-attachments` | `@axiomasoft/chatom-attachments` |
| `poll` | `axiomasoft/chatom-poll` | `axiomasoft/chatom-poll` | `@axiomasoft/chatom-poll` |
| `voice-message` | `axiomasoft/chatom-voice-message` | `axiomasoft/chatom-voice-message` | `@axiomasoft/chatom-voice-message` |
| `webhooks` | `axiomasoft/chatom-webhooks` | `axiomasoft/chatom-webhooks` | — |
| `forum` | `axiomasoft/chatom-forum` | `axiomasoft/chatom-forum` | `@axiomasoft/chatom-forum` |
| `testkit` | `axiomasoft/chatom-testkit` (development) | `axiomasoft/chatom-testkit` | `@axiomasoft/chatom-testkit` |

Packagist needs the package manifest at the repository root; a monorepo subdirectory cannot
serve as a package repository. See [Packagist's subdirectory issue](https://github.com/composer/packagist/issues/472).

## Owner setup

1. Create all repositories listed in `split.json` as empty public repositories, without an
   initial README or commit. Set their default branch to `main` after initialization and
   identify them as read-only mirrors. Branch rules must allow the split automation to
   update `main` without force pushes.
2. Protect the monorepo's `main` branch and release tags. Configure the `release` GitHub
   environment with required owner reviewers and deployment rules allowing `main` and
   package release tags. Every split push, GitHub Release and npm publication uses this
   environment. Do this before making credentials available.
3. Add environment secret `SPLIT_TOKEN`: a fine-grained token limited to the listed split
   repositories with Contents read/write. The workflow's normal token only reads the
   monorepo; it cannot write the mirrors. Rotate the token and keep its value out of URLs,
   logs and local Git configuration.
4. After the first main split, register each split URL with Packagist under its Composer
   name. Configure the GitHub integration/webhook for Packagist auto-update and verify it
   in Packagist. The core registration must point to `axiomasoft/chatom-core` while keeping
   the package name `axiomasoft/chatom`.
5. Configure npm access for the six `@axiomasoft` packages above. Add an automation-compatible
   npm token with publication rights as environment secret `NPM_TOKEN`; satisfy the npm
   organization's authentication policy. The workflow uses public access and provenance.
   `webhooks` has no npm package and skips npm publication.

## Local preparation

From a full clone, inspect a committed package split:

```bash
bash scripts/release/split-dry-run.sh poll
git for-each-ref refs/split-dry-run
```

The script takes one slug from `split.json`. It uses an installed `splitsh-lite`, otherwise
`git subtree split`, against committed `HEAD`. Commit package changes through the normal
coordinator process before checking them. No dependency installation or network access is
needed. The script creates `refs/split-dry-run/<slug>`, checks that the split root
`composer.json` has the mapped name, then deletes that ref on success or failure. An existing
ref is refused and preserved. The index, checked-out branch and HEAD are unchanged; split
objects may remain until normal Git garbage collection. Repeat for each slug as needed.

Prepare the package version and its nonempty `CHANGELOG.md` release section. Use the
package-aware version tooling described in [the upgrade guide](/upgrade). Inspect the
release manifests and npm tarballs before approving publication.

## First release order

1. After owner authorization, push the prepared monorepo `main` through the normal process.
   Approve the `Split packages` environment jobs and wait until **every** split repository
   has its initial `main` history and a correct root manifest.
2. Finish Packagist registration and auto-update setup against these initialized mirrors.
   Do not create package tags before the initial main splits succeed. This order follows
   [TYPO3's monorepository setup](https://docs.typo3.org/other/t3docs/render-guides/0.41/en-us/Developer/MonoRepository.html).
3. Obtain the existing full qualification for the exact release commit. The inherited
   `verify-qualified.sh` accepts successful push runs on `candidate/*` or legacy `v*` tags,
   not branch runs. The owner runs the established candidate qualification before package
   tagging; changing the tag convention alone is not qualification. All required workflows
   in the release gate map must have completed successfully on the same SHA.
4. Only after the owner approves publication, create the appropriate `<slug>/v1.0.0` tag
   on that qualified SHA using the owner's release procedure. Release packages in dependency
   order: core first, then its dependents, and forum after its required feature packages.
   Wait for each release to finish before proceeding with dependent packages.
5. The package tag starts `release.yml` and `split.yml`. The owner approves the split tag
   job after checking qualification. It sends only that package's split commit under
   `v1.0.0` to its initialized mirror. It never moves the mirror's `main` backwards or
   force-updates an existing tag. Verify Packagist observes the new version.
6. `release.yml` validates the tagged package's version and the full qualification, builds
   only that package's Composer archive and optional npm tarball using the shared archive
   builder, then attests their checksums. Owner approval allows the GitHub Release for the
   monorepo package tag. Notes come from that package's changelog. The tag must still point
   to the qualified SHA.
7. For packages with npm, the release calls `npm-publish.yml`. After environment approval,
   it checks the immutable identity, downloads the same attested tarball, checks its name,
   version and absence of `workspace:` constraints, and runs `pnpm publish` on that tarball.
   Stable versions use `latest`; prereleases use `next`. The npm token is available only to
   the publication step. No install or build runs with that token.

Later releases follow the same qualification and approval gates with an independent package
version. A release dispatch must run from the existing package tag itself. A partial
publication needs owner investigation: GitHub Release creation refuses an existing release,
and no workflow force-replaces tags or registry versions.
