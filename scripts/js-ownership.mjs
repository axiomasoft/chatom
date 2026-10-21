/**
 * Source import ownership of the JS owners: every `js` path the ownership catalogue
 * declares (per-package extra.chatom.owns; testkit is not scanned) imports
 *  - another owner only through the public `@axiomasoft/chatom[/<subpath>]` entry, never by a relative path;
 *  - no module subpath of another module, and core no module subpath at all;
 *  - in a headless entry (`core/js/core`, `packages/<slug>/js/{core,headless}`) no Vue, React, laravel-echo or UI subpath.
 * Runtime sources only, as js-quality runtimeSources(): tests, fixtures, the widget demo and build/test configs are
 * tooling (a test that needs two modules belongs in the root Composition suite, target-structure rule 8).
 * Dependency free (node:fs/path only), so the PHP architecture suite runs it without a workspace install:
 *   node scripts/js-ownership.mjs [--overlay <dir>]   (overlay: files at repository-relative paths, scanned as if present)
 */
import { existsSync, readdirSync, readFileSync, statSync } from "node:fs";
import { dirname, join, relative, resolve, sep } from "node:path";
import { fileURLToPath } from "node:url";

const root = resolve(dirname(fileURLToPath(import.meta.url)), "..");
const unscanned = new Set(["testkit"]);
const specifiers = /(?:\bfrom\s*|\bimport\s*\(?\s*|\bexport\s*\*\s*from\s*)["']([^"']+)["']/g;
const frameworks = /^(?:vue|react|react-dom|laravel-echo|pusher-js)(?:\/|$)|^@axiomasoft\/chatom(?:-[^/]+)?\/(?:vue|react|widget)(?:\/|$)/;

const posix = (path) => path.split(sep).join("/");
const tooling = (path) => /(?:^|\/)(?:__tests__|contractFixtures|widget-demo)\//.test(path) || /(?:\.test\.(?:ts|tsx)|\.d\.ts|\.config\.(?:ts|mjs|js))$/.test(path);

/** owner => repository-relative js directories, from every package ownership manifest. */
function jsOwners(repo = root) {
  const owners = {};
  const seen = new Set();
  const packages = join(repo, "packages");
  for (const slug of readdirSync(packages).sort()) {
    const path = join(packages, slug, "composer.json");
    if (!existsSync(path)) continue;
    const manifest = JSON.parse(readFileSync(path, "utf8"));
    const chatom = manifest.extra?.chatom ?? {};
    if (Object.hasOwn(chatom, "owners")) throw new Error(`Unsupported extra.chatom.owners in ${path}`);
    if (!Object.hasOwn(chatom, "owns")) throw new Error(`Missing extra.chatom.owns in ${path}`);
    const declared = [[slug, chatom.owns]];
    for (const [owner, declarations] of declared) {
      if (seen.has(owner)) throw new Error(`Duplicate owner [${owner}] in ${path}`);
      seen.add(owner);
      if (unscanned.has(owner)) continue;
      owners[owner] = (declarations.paths ?? []).filter((path) => path.endsWith("/js"));
    }
  }
  if (!seen.size) throw new Error("Missing ownership declarations");
  return owners;
}

const walk = (directory) => readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
  if (["node_modules", "dist", "generated"].includes(entry.name)) return [];
  const path = join(directory, entry.name);
  return entry.isDirectory() ? walk(path) : [path];
});

/** The owner whose js path is the longest prefix of a repository-relative path, with that path. */
function ownerOf(owners, path) {
  let found = null;
  for (const [owner, paths] of Object.entries(owners)) {
    for (const base of paths) {
      if ((path === base || path.startsWith(`${base}/`)) && (!found || base.length > found.base.length)) found = { owner, base };
    }
  }
  return found;
}

/** Module owner of a public subpath (`@axiomasoft/chatom/poll/vue` → poll); core for the core entries. */
function subpathOwner(owners, specifier) {
  for (const owner of Object.keys(owners)) {
    const name = `@axiomasoft/chatom-${owner}`;
    if (specifier === name || specifier.startsWith(`${name}/`)) return owner;
  }
  const segment = specifier.slice("@axiomasoft/chatom/".length).split("/")[0];
  return segment && segment in owners && segment !== "core" ? segment : "core";
}

/**
 * @param {string} repo
 * @param {Record<string, string>} overlay repository-relative path => source
 * @returns {string[]} violations, sorted
 */
export function checkSourceImports(repo = root, overlay = {}) {
  const owners = jsOwners(repo);
  const files = new Map();
  for (const paths of Object.values(owners)) {
    for (const base of paths) {
      const absolute = join(repo, base);
      if (!existsSync(absolute)) throw new Error(`Declared js path ${base} does not exist`);
      for (const file of walk(absolute)) {
        const path = posix(relative(repo, file));
        if (/\.(?:ts|tsx|vue|js|mjs)$/.test(path) && !tooling(path)) files.set(path, readFileSync(file, "utf8"));
      }
    }
  }
  for (const [path, source] of Object.entries(overlay)) {
    if (!ownerOf(owners, path)) throw new Error(`Overlay file ${path} lies outside every declared js path`);
    files.set(path, source);
  }

  const violations = [];
  for (const [path, source] of [...files].sort(([a], [b]) => a.localeCompare(b))) {
    const { owner, base } = ownerOf(owners, path);
    const entry = path.slice(base.length + 1).split("/")[0];
    const headless = (owner === "core" && entry === "core") || (owner !== "core" && ["core", "headless"].includes(entry));
    for (const [, specifier] of source.matchAll(specifiers)) {
      if (specifier.startsWith(".")) {
        const target = posix(relative(repo, resolve(repo, dirname(path), specifier)));
        const reached = ownerOf(owners, target);
        if (!reached || reached.owner !== owner) violations.push(`${path}: relative import "${specifier}" leaves ${owner} (${reached ? `into ${reached.owner}` : "outside every js path"})`);
        continue;
      }
      if (/^@axiomasoft\/chatom(?:[-/]|$)/.test(specifier)) {
        const target = subpathOwner(owners, specifier);
        if (target !== "core" && target !== owner) violations.push(`${path}: ${owner === "core" ? "core" : `module ${owner}`} imports module ${target} through "${specifier}"`);
      }
      if (headless && frameworks.test(specifier)) violations.push(`${path}: headless entry of ${owner} imports "${specifier}"`);
    }
  }
  return violations.sort();
}

/** Files under a fixture directory by repository-relative path. */
function readOverlay(directory) {
  const overlay = {};
  const owners = jsOwners(root);
  const relocate = (path) => path.replace(/^packages\/(?:core\/modules\/)?([^/]+)\/js(?=\/|$)/, (prefix, owner) => owners[owner]?.[0] ?? prefix);
  const visit = (current) => {
    for (const name of readdirSync(current)) {
      const path = join(current, name);
      if (statSync(path).isDirectory()) visit(path);
      else {
        const original = posix(relative(directory, path));
        const relocated = relocate(original);
        overlay[relocated] = readFileSync(path, "utf8").replace(specifiers, (match, specifier) => {
          if (!specifier.startsWith(".")) return match;
          const target = relocate(posix(relative(root, resolve(root, dirname(original), specifier))));
          const next = posix(relative(dirname(relocated), target));
          return match.replace(specifier, next.startsWith(".") ? next : `./${next}`);
        });
      }
    }
  };
  visit(directory);
  return overlay;
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const at = process.argv.indexOf("--overlay");
  const overlay = at > 0 ? readOverlay(resolve(process.argv[at + 1])) : {};
  try {
    const violations = checkSourceImports(root, overlay);
    if (violations.length) {
      console.error(violations.join("\n"));
      process.exitCode = 1;
    } else console.log("OK JS source imports");
  } catch (error) {
    console.error(error.message);
    process.exitCode = 2;
  }
}
