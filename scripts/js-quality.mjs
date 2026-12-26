import { createHash, randomUUID } from "node:crypto";
import { existsSync, mkdirSync, readFileSync, readdirSync, realpathSync, rmSync, writeFileSync } from "node:fs";
import { dirname, isAbsolute, join, relative, resolve } from "node:path";
import { spawnSync } from "node:child_process";
import { fileURLToPath } from "node:url";
import coverage from "istanbul-lib-coverage";
import ts from "typescript";

export const packages = {
  core: { contexts: ["core", "vue", "react", "widget"], floors: { lines: 90, statements: 90, functions: 90, branches: 85 } },
  attachments: { contexts: ["vue", "react"], floors: { lines: 80, statements: 80, functions: 80, branches: 75 } },
  "voice-message": { contexts: ["vue", "react"], floors: { lines: 80, statements: 80, functions: 80, branches: 75 } },
  poll: { contexts: ["vue", "react"], floors: { lines: 80, statements: 80, functions: 80, branches: 75 } },
  forum: { contexts: ["combined"], floors: { lines: 80, statements: 80, functions: 80, branches: 75 } },
  testkit: { contexts: ["combined"], floors: { lines: 80, statements: 80, functions: 80, branches: 75 } },
};

const root = resolve(dirname(fileURLToPath(import.meta.url)), "..");

/** Directory of a JS owner in the package workspace. */
export function ownerDirectory(repo, name) {
  return join(repo, "packages", name);
}
const hash = (value) => createHash("sha256").update(value).digest("hex");

/** Locate private-plan references in comments, without treating strings or JSX text as comments. */
export function historyComments(source, filename = "source.ts") {
  const sections = filename.endsWith(".vue")
    ? [...source.matchAll(/<script\b[^>]*>([\s\S]*?)<\/script>/g)].map((match) => ({ text: match[1], offset: match.index + match[0].indexOf(">") + 1 }))
    : [{ text: source, offset: 0 }];
  const found = new Map();
  const marker = /\bPLAN[23]\.|\bP\d{2}(?:\.\d+)?\b|(?:\bplan\s+)?§(?:\d|[A-Z])|\bresearch\/P\d|\breview finding\s*#?\d|\bFIX\s+\d|\bDEFER\s+#\d/;
  for (const { text, offset } of sections) {
    const ast = ts.createSourceFile(filename, text, ts.ScriptTarget.Latest, true, filename.endsWith(".tsx") ? ts.ScriptKind.TSX : ts.ScriptKind.TS);
    const collect = (ranges) => {
      for (const range of ranges ?? []) {
        if (marker.test(text.slice(range.pos, range.end))) found.set(offset + range.pos, { start: offset + range.pos, end: offset + range.end });
      }
    };
    const visit = (node) => {
      collect(ts.getLeadingCommentRanges(text, node.pos));
      collect(ts.getTrailingCommentRanges(text, node.end));
      ts.forEachChild(node, visit);
    };
    visit(ast);
  }
  return [...found.values()].sort((a, b) => a.start - b.start);
}

export function checkCommentHygiene(repo = root) {
  const violations = [];
  const owners = readdirSync(join(repo, "packages")).map((owner) => join(repo, "packages", owner));
  for (const owner of owners) {
    const directory = join(owner, "js");
    if (!existsSync(directory)) continue;
    for (const path of walk(directory)) {
      if (!/\.(?:ts|tsx|vue)$/.test(path) || /[\\/](?:generated|__tests__|node_modules)[\\/]/.test(path)) continue;
      const source = readFileSync(path, "utf8");
      for (const range of historyComments(source, path)) violations.push(`${relative(repo, path)}:${source.slice(0, range.start).split("\n").length}: private-plan reference in comment`);
    }
  }
  if (violations.length) throw new Error(violations.join("\n"));
}

function walk(directory) {
  return readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
    const path = join(directory, entry.name);
    return entry.isDirectory() ? walk(path) : [path];
  });
}

export function runtimeSources(owner) {
  const runtime = new Map();
  const emitsRuntime = (path, visiting = new Set()) => {
    if (runtime.has(path)) return runtime.get(path);
    // A re-export cycle without an executable declaration has no runtime body.
    if (visiting.has(path)) return false;
    visiting = new Set([...visiting, path]);
    const output = ts.transpileModule(readFileSync(path, "utf8"), {
      fileName: path,
      compilerOptions: { target: ts.ScriptTarget.ESNext, module: ts.ModuleKind.ESNext, jsx: ts.JsxEmit.ReactJSX },
    }).outputText;
    const ast = ts.createSourceFile(path, output, ts.ScriptTarget.Latest, true, ts.ScriptKind.JS);
    const result = ast.statements.some((statement) => {
      if (ts.isEmptyStatement(statement)) return false;
      if (!ts.isExportDeclaration(statement)) return true;
      if (!statement.moduleSpecifier) return !!statement.exportClause && ts.isNamedExports(statement.exportClause) && statement.exportClause.elements.length > 0;
      if (!ts.isStringLiteral(statement.moduleSpecifier) || !statement.moduleSpecifier.text.startsWith(".")) return true;
      const target = resolve(dirname(path), statement.moduleSpecifier.text.replace(/\.js$/, ".ts"));
      return !existsSync(target) || emitsRuntime(target, visiting);
    });
    runtime.set(path, result);
    return result;
  };
  return walk(join(owner, "js")).filter((path) => {
    const local = relative(owner, path).replaceAll("\\", "/");
    if (!/\.(?:ts|tsx|vue)$/.test(local) || /(?:^|\/)(?:__tests__|generated|contractFixtures|widget-demo)\//.test(local)
      || /(?:\.test\.(?:ts|tsx)|\.d\.ts|(?:vite|vitest)\.config\.ts)$/.test(local)) return false;
    if (path.endsWith(".vue")) return true;
    return emitsRuntime(path);
  }).sort();
}

export function sourceFingerprint(owner) {
  return Object.fromEntries(runtimeSources(owner).map((path) => [relative(owner, path).replaceAll("\\", "/"), hash(readFileSync(path))]));
}

/** The package workspace used by ownerDirectory, including local semver peers and test-only workspace dependencies. */
function coverageInputOwners(owner, repo) {
  const workspace = new Map();
  for (const entry of readdirSync(join(repo, "packages"), { withFileTypes: true })) {
    if (!entry.isDirectory()) continue;
    const directory = resolve(repo, "packages", entry.name);
    const path = join(directory, "package.json");
    if (!existsSync(path)) continue;
    const manifest = JSON.parse(readFileSync(path, "utf8"));
    if (typeof manifest.name !== "string" || !manifest.name) throw new Error(`Missing workspace package name: ${path}`);
    if (workspace.has(manifest.name)) throw new Error(`Duplicate workspace package: ${manifest.name}`);
    workspace.set(manifest.name, { directory, manifest });
  }
  const current = [...workspace.values()].find((entry) => entry.directory === resolve(owner));
  if (!current) throw new Error(`Missing coverage owner manifest: ${owner}`);
  const visited = new Set();
  const visit = (entry) => {
    if (visited.has(entry.directory)) return;
    // Peer and development dependency cycles are legal; include each reachable owner once.
    visited.add(entry.directory);
    for (const kind of ["dependencies", "devDependencies", "peerDependencies", "optionalDependencies"]) {
      const dependencies = entry.manifest[kind] ?? {};
      if (typeof dependencies !== "object" || Array.isArray(dependencies)) throw new Error(`Invalid ${kind}: ${entry.directory}`);
      for (const [name, version] of Object.entries(dependencies)) {
        if (typeof version !== "string") throw new Error(`Invalid dependency version: ${entry.manifest.name} -> ${name}`);
        const dependency = workspace.get(name);
        if (dependency) visit(dependency);
        else if (version.startsWith("workspace:")) throw new Error(`Missing workspace dependency: ${entry.manifest.name} -> ${name}`);
      }
    }
  };
  visit(current);
  return [...visited];
}

export function inputFingerprint(owner, repo) {
  const paths = coverageInputOwners(owner, repo).flatMap((directory) => [
    ...walk(join(directory, "js")),
    ...readdirSync(directory).filter((name) => /^(?:package\.json|tsconfig.*\.json|.*\.(?:[cm]?js|[cm]?ts|tsx))$/.test(name)).map((name) => join(directory, name)),
  ]);
  for (const shared of ["pnpm-lock.yaml", "pnpm-workspace.yaml", "package.json", "scripts/js-quality.mjs"]) {
    const path = resolve(repo, shared);
    if (existsSync(path)) paths.push(path);
  }
  return Object.fromEntries([...new Set(paths)].sort().map((path) => [relative(repo, path).replaceAll("\\", "/"), hash(readFileSync(path))]));
}

export function mergeReports(owner, reports) {
  const map = coverage.createCoverageMap({});
  for (const report of reports) {
    const normalized = {};
    for (const [key, value] of Object.entries(report)) {
      const path = realpathSync(isAbsolute(key) ? key : resolve(owner, key));
      const local = relative(realpathSync(owner), path);
      if (local.startsWith("..") || isAbsolute(local)) throw new Error(`Coverage source outside owner: ${key}`);
      if (value.path && realpathSync(isAbsolute(value.path) ? value.path : resolve(owner, value.path)) !== path) {
        throw new Error(`Coverage path mismatch: ${key}`);
      }
      normalized[path] = { ...value, path };
    }
    map.merge(normalized);
  }
  return map;
}

export function checkFloors(summary, floors, label) {
  for (const [metric, floor] of Object.entries(floors)) {
    const { total, covered } = summary[metric];
    // Compare counts directly: Istanbul's displayed percentages are rounded.
    if (total > 0 && covered * 100 < floor * total) throw new Error(`${label}: ${metric} ${summary[metric].pct}% < ${floor}%`);
  }
}

export function checkPackageCoverage(repo, name, specification = packages[name]) {
  const owner = ownerDirectory(repo, name);
  const current = sourceFingerprint(owner);
  const reports = [];
  let run;
  for (const context of specification.contexts) {
    const directory = resolve(repo, "coverage", name, context);
    const reportPath = join(directory, "coverage-final.json");
    const metadataPath = join(directory, "source.json");
    if (!existsSync(reportPath) || !existsSync(metadataPath)) throw new Error(`${name}: missing context ${context}`);
    const metadata = JSON.parse(readFileSync(metadataPath, "utf8"));
    if (metadata.package !== name || metadata.context !== context || !metadata.run
      || (run && metadata.run !== run)) throw new Error(`${name}: incompatible context ${context}`);
    run = metadata.run;
    const bytes = readFileSync(reportPath);
    if (metadata.report !== hash(bytes) || JSON.stringify(metadata.sources) !== JSON.stringify(current)) {
      throw new Error(`${name}: stale coverage ${context}`);
    }
    if (JSON.stringify(metadata.inputs) !== JSON.stringify(inputFingerprint(owner, repo))) throw new Error(`${name}: stale test/config inputs ${context}`);
    reports.push(JSON.parse(bytes));
  }
  const map = mergeReports(owner, reports);
  const sources = runtimeSources(owner).map((path) => realpathSync(path));
  for (const source of sources) {
    if (!map.files().includes(source)) throw new Error(`${name}: missing runtime source ${relative(owner, source)}`);
    const counters = map.fileCoverageFor(source).data;
    if (Object.keys(counters.s).length > 0 && !Object.values(counters.s).some((count) => count > 0)) {
      throw new Error(`${name}: entirely untested runtime source ${relative(owner, source)}`);
    }
  }
  for (const file of map.files()) {
    if (!sources.includes(file)) throw new Error(`${name}: unexpected non-runtime source ${relative(owner, file)}`);
  }
  const summary = map.getCoverageSummary().toJSON();
  checkFloors(summary, specification.floors, name);
  return { package: name, contexts: specification.contexts, files: sources.length, summary };
}

const bundleSpecifiers = /(?:\bfrom\s*|\bimport\s*\(?\s*)["']([^"']+)["']/g;

/**
 * The published import graph of the workspace: headless entries import
 * no framework, Echo or module UI; Vue/React entries import their framework and the core entries only;
 * no module UI imports a sibling module. Every other specifier or relative escape is a violation.
 */
export function checkBundleGraph(repo = root) {
  const workspace = join(repo, "packages");
  const violations = [];
  const kinds = { core: [], headless: [], vue: [/^vue(?:\/|$)/, /^@axiomasoft\/chatom\/vue$/], react: [/^react(?:-dom)?(?:\/|$)/, /^@axiomasoft\/chatom\/react$/] };
  const entries = [];
  for (const owner of readdirSync(workspace)) {
    const dist = join(workspace, owner, "dist");
    if (!existsSync(dist)) continue;
    for (const name of readdirSync(dist, { withFileTypes: true }).filter((entry) => entry.isDirectory()).map((entry) => entry.name)) {
      if (name in kinds) entries.push({ kind: name, owner, directory: join(dist, name), label: owner === "core" ? name : `${owner}/${name}` });
      else if (owner === "core" && !["widget", "generated", "shared"].includes(name)) {
        violations.push(`${relative(repo, join(dist, name))}: companion output remains in core`);
      }
    }
  }
  if (!entries.length) throw new Error("No built entries under packages/*/dist");
  const own = (specifier) => specifier === "@axiomasoft/chatom";
  // A module UI reaches its own headless client through the public subpath.
  const ownHeadless = (owner, specifier) => owner !== "core" && specifier === `@axiomasoft/chatom-${owner}`;
  for (const { kind, owner, directory, label } of entries) {
    const headless = kind === "core" || kind === "headless";
    for (const path of walk(directory).filter((file) => file.endsWith(".js"))) {
      const source = readFileSync(path, "utf8");
      for (const [, specifier] of source.matchAll(bundleSpecifiers)) {
        const relativeTarget = specifier.startsWith(".") ? relative(directory, resolve(dirname(path), specifier)) : null;
        const allowed = relativeTarget !== null ? !relativeTarget.startsWith("..") && !isAbsolute(relativeTarget)
          : label === "core" ? false
          : own(specifier) || ownHeadless(owner, specifier) || (!headless && kinds[kind].some((pattern) => pattern.test(specifier)));
        if (!allowed) violations.push(`${relative(repo, path)}: ${label} imports "${specifier}"`);
      }
    }
  }
  if (violations.length) throw new Error(violations.join("\n"));
  return { entries: entries.map((entry) => entry.label).sort() };
}

export function collectCoverage(repo = root, selected = Object.keys(packages)) {
  const run = randomUUID();
  for (const name of selected) {
    const specification = packages[name];
    if (!specification) throw new Error(`Unknown coverage package: ${name}`);
    try {
      checkPackageCoverage(repo, name, specification);
      console.log(`${name}: reuse verified coverage for unchanged source, tests and config`);
      continue;
    } catch {
      // Missing, stale or deficient evidence requires a real collection.
    }
    const owner = ownerDirectory(repo, name);
    const sources = sourceFingerprint(owner);
    const inputs = inputFingerprint(owner, repo);
    for (const context of specification.contexts) {
      const config = name === "testkit" ? "vitest.config.ts" : name === "forum" ? "js/vitest.config.ts" : `js/${context}/vitest.config.ts`;
      const directory = resolve(repo, "coverage", name, context);
      rmSync(directory, { recursive: true, force: true });
      const includes = Object.keys(sources).flatMap((path) => ["--coverage.include", path]);
      const result = spawnSync("pnpm", ["exec", "vitest", "run", "--config", config, "--coverage", ...includes], { cwd: owner, stdio: "inherit" });
      if (result.error || result.status !== 0) throw new Error(`${name}/${context}: coverage run failed (${result.status}): ${result.error?.message ?? "tests failed"}`);
      if (JSON.stringify(sources) !== JSON.stringify(sourceFingerprint(owner))) throw new Error(`${name}: source changed during coverage collection`);
      if (JSON.stringify(inputs) !== JSON.stringify(inputFingerprint(owner, repo))) throw new Error(`${name}: test/config inputs changed during coverage collection`);
      const bytes = readFileSync(join(directory, "coverage-final.json"));
      mkdirSync(directory, { recursive: true });
      writeFileSync(join(directory, "source.json"), JSON.stringify({ package: name, context, run, sources, inputs, report: hash(bytes) }, null, 2) + "\n");
    }
  }
}

async function main(command) {
  if (command === "hygiene") {
    checkCommentHygiene();
    console.log("OK JS comment hygiene");
  } else if (command === "bundle-graph") {
    console.log(`OK JS bundle graph: ${checkBundleGraph().entries.join(", ")}`);
    // The same ownership on the sources: relative escapes, sibling subpaths and headless framework imports.
    const { checkSourceImports } = await import("./js-ownership.mjs");
    const violations = checkSourceImports(root);
    if (violations.length) throw new Error(violations.join("\n"));
    console.log("OK JS source imports");
  } else if (command === "public-types") {
    const { checkPublicTypes } = await import("./js-public-types.mjs");
    console.log(JSON.stringify(await checkPublicTypes(root), null, 2));
  } else if (command === "coverage" || command === "coverage-check") {
    if (command === "coverage") {
      const selection = process.argv.slice(3);
      if (selection.some((arg) => !arg.startsWith("--package="))) throw new Error("Only --package=<owner> is supported");
      collectCoverage(root, selection.length ? selection.map((arg) => arg.slice("--package=".length)) : Object.keys(packages));
    }
    const results = Object.keys(packages).map((name) => checkPackageCoverage(root, name));
    writeFileSync(resolve(root, "coverage", "packages.json"), JSON.stringify(results, null, 2) + "\n");
    for (const result of results) console.log(`${result.package}: ${result.files} runtime files; ${Object.entries(result.summary).map(([key, value]) => `${key}=${value.pct}%`).join(" ")}`);
  } else throw new Error("Usage: node scripts/js-quality.mjs public-types|hygiene|bundle-graph|coverage|coverage-check");
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  main(process.argv[2]).catch((error) => { console.error(error.message); process.exitCode = 1; });
}
