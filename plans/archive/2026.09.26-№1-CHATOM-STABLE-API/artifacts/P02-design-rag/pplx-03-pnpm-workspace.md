# pplx-03 — perplexity search, 2026-09-26

**Query A:** pnpm 10 workspace: "workspace:^" in peerDependencies replaced on pnpm publish with ^version; pnpm -r run topological order; pnpm-workspace.yaml onlyBuiltDependencies; packageManager field corepack

**Answer A (verbatim table):**

| Настройка | Как это работает |
|:--|:--|
| workspace:^ в peerDependencies | При pnpm pack / pnpm publish pnpm заменяет workspace-протокол на semver-диапазон, основанный на версии соответствующего пакета в workspace. Например, если локальный пакет имеет версию 1.5.0, ожидаемый результат — ^1.5.0. Это правило распространяется на workspace:-зависимости; документация не выделяет peerDependencies как исключение. Проверьте результат через pnpm pack, если важен именно опубликованный manifest. |
| pnpm -r run build | Рекурсивный запуск по умолчанию выполняется в топологическом порядке: зависимые пакеты запускаются после пакетов, от которых зависят. Циклы между workspace-пакетами могут нарушить гарантию порядка; --parallel запускает совпавшие пакеты параллельно. |
| onlyBuiltDependencies | Список в pnpm-workspace.yaml разрешает install lifecycle-скрипты перечисленным пакетам; не перечисленные скрипты по умолчанию блокируются. |

**Query B:** pnpm 11 and pnpm 12 breaking changes: blocked dependency build scripts setting name (onlyBuiltDependencies vs allowBuilds), esbuild postinstall, pnpm-workspace.yaml settings, packageManager field, minimum Node.js version

**Answer B (verbatim, abridged):**

pnpm 11 and 12 share the migration changes: allowBuilds replaces the old build-script allow/deny settings, pnpm settings move into pnpm-workspace.yaml, and Node.js 22+ is required to run the pnpm CLI. … From pnpm 11, dependency lifecycle scripts that aren’t approved are blocked by default, and strictDepBuilds defaults to true. The old settings—onlyBuiltDependencies, … ignoreDepScripts—are removed in favor of one allowBuilds map.
```
# pnpm-workspace.yaml
allowBuilds:
  esbuild: true
```
… Starting in pnpm 11, pnpm no longer reads settings from the pnpm field in package.json. … pnpm 11: requires Node.js 22 or newer … pnpm 12: is a native executable … installing it through npm requires Node.js 22.13 or newer. … pnpm 12 reports unrecognized keys in pnpm-workspace.yaml … With a matching packageManager pin, an unrecognized setting causes the command to fail.

**Sources:** pnpm.io/cli/approve-builds · pnpm.io/settings · pnpm.io/blog/releases/11.0 · pnpm.io/installation · pnpm.io/blog/releases/12.0

**Primary confirmation:** `http-01-registry-and-pnpm.md` (pnpm.io release notes 11.0/12.0 fetched; npm registry dist-tags).

**context7 (`/websites/pnpm_io`, query «workspace protocol … converted to semver range on pnpm publish»):** «The `catalog:` protocol is removed when running `pnpm publish` or `pnpm pack`. This is similar to the `workspace:` protocol, which is also replaced on publish.» (pnpm.io/catalogs); pnpm 11.26 / 12.2: catalogs may hold `workspace:` ranges, «both protocols are replaced on publish».
