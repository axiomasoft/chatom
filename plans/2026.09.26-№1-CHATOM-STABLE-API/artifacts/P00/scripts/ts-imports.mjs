#!/usr/bin/env node
// TS/Vue cross-workspace import matrix (PLAN2.P00.2). Node, no dependencies.
// Usage: node ts-imports.mjs --root=<repo> --out=<file.json>
// Edges: `@chatom/<name>[/sub]` specifiers mapped to the workspace that declares that package
// name, plus relative specifiers that resolve outside the importing workspace. Walks only
// `git ls-files clients/*/src`, output is sorted and has no timestamps or absolute paths.
import { execFileSync } from 'node:child_process';
import { readFileSync, writeFileSync } from 'node:fs';
import path from 'node:path';

const args = Object.fromEntries(process.argv.slice(2).map((a) => a.replace(/^--/, '').split('=')));
const root = path.resolve(args.root ?? process.cwd());
if (!args.out) {
  console.error('usage: node ts-imports.mjs --root=<repo> --out=<file.json>');
  process.exit(2);
}

const git = (...patterns) =>
  execFileSync('git', ['-C', root, 'ls-files', '--', ...patterns], { encoding: 'utf8' })
    .split('\n')
    .filter(Boolean)
    .sort();

const byName = {};
for (const manifest of git('clients/*/package.json')) {
  byName[JSON.parse(readFileSync(path.join(root, manifest), 'utf8')).name] = manifest.split('/')[1];
}

const SPECIFIER = /(?:import|export)\s[^'"]*?from\s*['"]([^'"]+)['"]|import\s*\(\s*['"]([^'"]+)['"]\s*\)|import\s+['"]([^'"]+)['"]/g;
const edges = {};
const add = (from, to, specifier) => {
  edges[from] ??= {};
  edges[from][to] ??= { count: 0, specifiers: new Set() };
  edges[from][to].count += 1;
  edges[from][to].specifiers.add(specifier);
};

for (const file of git('clients/*/src/*.ts', 'clients/*/src/*.tsx', 'clients/*/src/*.vue')) {
  const from = file.split('/')[1];
  const text = readFileSync(path.join(root, file), 'utf8');
  for (const match of text.matchAll(SPECIFIER)) {
    const specifier = match[1] ?? match[2] ?? match[3];
    if (specifier.startsWith('@chatom/')) {
      const name = specifier.split('/').slice(0, 2).join('/');
      const to = byName[name] ?? `unknown:${name}`;
      if (to !== from) add(from, to, specifier);
    } else if (specifier.startsWith('.')) {
      const resolved = path.posix.normalize(path.posix.join(path.posix.dirname(file), specifier));
      const to = resolved.startsWith('clients/') ? resolved.split('/')[1] : `outside:${resolved}`;
      if (to !== from) add(from, to, specifier);
    }
  }
}

const sorted = (value) =>
  value instanceof Set
    ? [...value].sort()
    : value && typeof value === 'object' && !Array.isArray(value)
      ? Object.fromEntries(Object.keys(value).sort().map((key) => [key, sorted(value[key])]))
      : value;

writeFileSync(args.out, `${JSON.stringify({ imports_ts: sorted(edges), workspaces: sorted(byName) }, null, 4)}\n`);
