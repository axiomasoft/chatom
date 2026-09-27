# http-01 — primary checks, 2026-09-26 (designer, host PHP 8.3.33 / Composer 2, git)

## npm registry dist-tags (`curl https://registry.npmjs.org/<pkg>`)

| Package | latest | Note |
|:--|:--|:--|
| pnpm | 12.6.0 | `engines.node >=18.*` in manifest; installer note: npm-install needs Node ≥ 22.13 (pnpm.io/installation) |
| vite | 8.3.1 | repo pins `^5.4` → latest 5.x `5.4.21` |
| vitest | 5.0.2 | repo pins `^2.1.8` |
| publint | 0.3.24 | new devDependency |
| @arethetypeswrong/cli | 0.18.5 | new devDependency |
| typescript | 7.0.2 | repo pins `^5.7.2` (stays 5.x) |
| vue-tsc | 3.3.11 | repo pins `^2.2.0` |
| @vitejs/plugin-vue | 6.0.9 | repo pins `^5.2.0` |

## pnpm release notes (WebFetch)

- pnpm.io/blog/releases/11.0: «The new `allowBuilds` setting replaces legacy build options … a map from package name patterns to booleans»; «pnpm 11 requires Node.js 22 or newer»; «pnpm-specific settings must now live in `pnpm-workspace.yaml` … The `pnpm` field in `package.json` is no longer read»; `minimumReleaseAge` default 1440 minutes.
- pnpm.io/blog/releases/12.0: «An unrecognized setting in `pnpm-workspace.yaml` is reported — … fails installations when encountering unknown configuration keys (if the project pins a pnpm version matching the running one)».

## Rector (Packagist + source)

- `repo.packagist.org/p2/rector/rector.json` → latest `2.6.7`.
- `rector-src@main rules/Renaming/NodeManipulator/ClassRenamer.php` (copy: `http-02-rector-ClassRenamer.php.txt`): `refactorClassLike()` rewrites only `implements` of `Class_`; namespace/class declaration and file location are not changed.

## git archive with nested `.gitattributes` (scratch repo)

`packages/voice/.gitattributes` = `/js export-ignore`, `/package.json export-ignore`, `/tests export-ignore`:
```
$ git archive HEAD packages/voice | tar -t
packages/ packages/voice/ packages/voice/.gitattributes packages/voice/composer.json packages/voice/src/ packages/voice/src/A.php
$ git archive HEAD:packages/voice | tar -t        # split-repo view
.gitattributes composer.json src/ src/A.php
```
→ anchored directory patterns without `/**` exclude the whole directory in both views.

## Composer `self.version` with path repositories (scratch monorepo)

Root project `require axiomasoft/chatom-full: 1.0.0-rc.1`, path repo `packages/*` with `options.versions` = `1.0.0-rc.1` for all; `chatom-poll` requires `axiomasoft/chatom: self.version`; metapackage `full` requires both at `self.version`:
```
- Locking axiomasoft/chatom (1.0.0-rc.1) / chatom-full (1.0.0-rc.1) / chatom-poll (1.0.0-rc.1)   ✓
```
Isolated harness (`packages/poll` as root, path repo `../*`, same versions map):
```
Root composer.json requires axiomasoft/chatom 1.0.0 (exact version match …), found axiomasoft/chatom[1.0.0-rc.1]   ✗
$ COMPOSER_ROOT_VERSION=1.0.0-rc.1 composer update   →  Locking axiomasoft/chatom (1.0.0-rc.1)   ✓
```
→ `self.version` in an isolated install requires `COMPOSER_ROOT_VERSION` equal to the versions map.
