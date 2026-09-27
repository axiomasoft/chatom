# pplx-01 — perplexity search, 2026-09-26

**Query:** Composer monorepo split packages lockstep: using "self.version" for inter-package require constraints (Filament v3/v4 packages composer.json), how it resolves with path repositories options.versions and with split read-only repos tagged same version; pitfalls

**Answer (verbatim, abridged only by removing blank lines):**

self.version is an exact same-version constraint, not a shorthand for “any compatible version.” It works well for lockstep packages when the package being resolved has a real version—such as a shared release tag or an explicit path-repository version—but it can surprise you on an untagged monorepo branch, where the inferred version may be dev-main or dev-master.

## What self.version means
In a package’s require, self.version means “require the version of this package.” Composer substitutes the requiring package’s version when it builds the dependency constraint; it does not mean ^<version> … So if package A is version 3.2.1 and requires package B at self.version, B must be available at exactly 3.2.1.

## With a path repository
A path repository exposes local package directories to the root project. Composer tries to infer each package’s version from local VCS state; if it cannot, it falls back to dev-master. The repository’s options.versions map can override that inferred version. … With both packages exposed as 3.2.1, a package’s self.version requirement can match the other package. If the path repo instead presents one package as dev-main and the requiring package as 3.2.1, the exact constraint will not match. Make sure the override map covers every local package whose version must participate in lockstep resolution, and that the mapped versions agree.

## With split read-only repositories
If each split repository is tagged at the same release version, Composer sees each package’s version from its own VCS tag. A self.version requirement in a tagged 3.2.1 package therefore requires the peer package’s 3.2.1 release. … avoid publishing a package whose required peer package at that version has not yet been made available.

## Pitfalls
- Untagged branch mismatch: path packages may resolve as dev-main/dev-master … Use consistent options.versions for local monorepo development, or test with actual tags.
- Partial overrides: overriding only some package versions can leave the local solver with an inconsistent set. Keep the map complete and aligned.
- Root project requirements: repositories are root-only; … A dependency’s own repository declarations are ignored.

**Sources:** getcomposer.org/doc/04-schema.md · getcomposer.org/doc/05-repositories.md
