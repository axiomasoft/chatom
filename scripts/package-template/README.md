# Package template

Copy these files into `packages/<slug>/`, renaming `composer.json.dist` to `composer.json`. Replace `{{slug}}` with the directory slug (for example, `forum`) and `{{Name}}` with the existing namespace segment (for example, `Forum` or `VoiceMessage`). Preserve existing class names and provider behavior.

1. Move the module files with `git mv`, preserving `src/`, `tests/` and resource directories. This template supplies package tooling; keep the module's existing test bootstrap and base test case.
2. Copy the module's complete ownership declaration from core into `extra.chatom.owns`, changing only repository-relative paths. Declare only directories that exist, including `database` and `docs` when present. Remove that module's core ownership entry in the same change. Every category keeps its existing format and entries.
3. The dependency list starts from forum. Keep only the Illuminate components and extensions actually used by the package; declare runtime dependencies in `require`. Keep attachments in `require-dev` for forum and voice-message tests; remove it from other packages that do not use it. Adjust `suggest`, fixture classmaps and provider names to match existing files.
4. Keep the `../*` path repository and stable `options.versions` for dependencies used locally. Package manifests have no `minimum-stability` or `prefer-stable`. Keep `config.allow-plugins.pestphp/pest-plugin` enabled for a package's own vendor installation.
5. Add a package README and `CHANGELOG.md` with an Unreleased entry. Install locally with `COMPOSER_ROOT_VERSION=1.0.0 composer install`, then run `scripts/t sqlite -p <slug>` from the monorepo and `composer deps` from the package. Composer ignores dependency repositories when consumers install the package.

The PHPUnit template scans only `src/` and runs `tests/` against SQLite in memory. The dependency analyser preserves the core configuration's check for Illuminate usages hidden by Testbench's framework replacement. The Infection configuration uses the shared root harness and writes under `var/mutation/<slug>`; copying it does not require running mutation tests. Archive export rules omit development files.
