import assert from "node:assert/strict";
import { createHash } from "node:crypto";
import { mkdtempSync, mkdirSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { spawnSync } from "node:child_process";
import { after, test } from "node:test";
import { checkBundleGraph, checkFloors, checkPackageCoverage, historyComments, inputFingerprint, mergeReports, packages, runtimeSources, sourceFingerprint } from "../../scripts/js-quality.mjs";
import "./js-public-types.test.mjs";
import { checkSourceImports } from "../../scripts/js-ownership.mjs";

test("comment hygiene covers TS, TSX and Vue while preserving literal values", () => {
  assert.equal(historyComments('const x = "PLAN3.P12.18"; // plan §3.1\n').length, 1);
  assert.equal(historyComments('const x = "PLAN3.P12.18";\n').length, 0);
  assert.equal(historyComments('const x = <span>PLAN3.P12.18</span>; // P12.18\n', 'source.tsx').length, 1);
  assert.equal(historyComments('<script setup lang="ts">\n// P12.18\nconst x = "PLAN3.P12.18";\n</script>', 'source.vue').length, 1);
  assert.equal(historyComments('// Keep message revisions monotonic.\n').length, 0);
});

const scratch = mkdtempSync(join(tmpdir(), "chatom-js-quality-"));
after(() => rmSync(scratch, { recursive: true, force: true }));
let serial = 0;

function fixture() {
  const repo = join(scratch, String(serial++));
  const owner = join(repo, "packages/core");
  mkdirSync(join(owner, "js"), { recursive: true });
  const source = join(owner, "js/runtime.ts");
  writeFileSync(source, "export const value = () => 42;\n");
  writeFileSync(join(owner, "package.json"), JSON.stringify({ name: "@axiomasoft/chatom" }));
  return { repo, owner, source };
}

function fileReport(path, statement = 1, branches = [1, 1]) {
  const location = { start: { line: 1, column: 0 }, end: { line: 1, column: 20 } };
  return { [path]: { path, statementMap: { 0: location }, fnMap: { 0: { name: "value", decl: location, loc: location, line: 1 } },
    branchMap: { 0: { loc: location, type: "cond-expr", locations: [location, location], line: 1 } },
    s: { 0: statement }, f: { 0: statement }, b: { 0: branches } } };
}

function reports(f, missing, report = fileReport(f.source)) {
  const name = f.name ?? "core";
  for (const context of packages[name].contexts) {
    if (context === missing) continue;
    const directory = join(f.repo, "coverage", name, context);
    mkdirSync(directory, { recursive: true });
    const bytes = JSON.stringify(report);
    writeFileSync(join(directory, "coverage-final.json"), bytes);
    writeFileSync(join(directory, "source.json"), JSON.stringify({ package: name, context, run: "fixture-run",
      sources: sourceFingerprint(f.owner), inputs: inputFingerprint(f.owner, f.repo), report: createHash("sha256").update(bytes).digest("hex") }));
  }
}

test("type-only modules, tests and generated contracts do not inflate runtime scope", () => {
  const f = fixture();
  writeFileSync(join(f.owner, "js/types.ts"), "export interface Shape { x: string }\n");
  writeFileSync(join(f.owner, "js/noop.ts"), "export {};\n");
  writeFileSync(join(f.owner, "js/typeBarrel.ts"), "export * from './types.js';\n");
  writeFileSync(join(f.owner, "js/nextBarrel.ts"), "export * from './typeBarrel.js';\n");
  writeFileSync(join(f.owner, "js/runtime.test.ts"), "export const ignored = 1;\n");
  writeFileSync(join(f.owner, "js/view.vue"), "<template><p>Hello</p></template>\n");
  assert.deepEqual(runtimeSources(f.owner), [f.source, join(f.owner, "js/view.vue")]);
  writeFileSync(join(f.owner, "js/valueBarrel.ts"), "export * from './runtime.js';\n");
  assert.ok(runtimeSources(f.owner).includes(join(f.owner, "js/valueBarrel.ts")));
});

test("all four contexts and complete runtime source are required", () => {
  const f = fixture();
  reports(f, "widget");
  assert.throws(() => checkPackageCoverage(f.repo, "core"), /missing context widget/);
  reports(f);
  assert.equal(checkPackageCoverage(f.repo, "core").files, 1);
  writeFileSync(join(f.owner, "js/forgotten.ts"), "export const forgotten = 1;\n");
  reports(f);
  assert.throws(() => checkPackageCoverage(f.repo, "core"), /missing runtime source js\/forgotten.ts/);
});

test("an entirely untested runtime module fails even when aggregate floors pass", () => {
  const f = fixture();
  reports(f, undefined, fileReport(f.source, 0));
  assert.throws(() => checkPackageCoverage(f.repo, "core"), /entirely untested/);
});

test("changed source, changed report and mixed collection runs fail closed", () => {
  const f = fixture();
  reports(f);
  writeFileSync(f.source, "export const value = () => 43;\n");
  assert.throws(() => checkPackageCoverage(f.repo, "core"), /stale coverage/);
  reports(f);
  writeFileSync(join(f.repo, "coverage/core/widget/coverage-final.json"), "{}");
  assert.throws(() => checkPackageCoverage(f.repo, "core"), /stale coverage/);
  reports(f);
  const metadataPath = join(f.repo, "coverage/core/widget/source.json");
  const metadata = JSON.parse(readFileSync(metadataPath, "utf8"));
  metadata.run = "different-run";
  writeFileSync(metadataPath, JSON.stringify(metadata));
  assert.throws(() => checkPackageCoverage(f.repo, "core"), /incompatible context widget/);
});

test("test and config edits invalidate reports even when runtime source is unchanged", () => {
  const f = fixture();
  reports(f);
  writeFileSync(join(f.owner, "js/runtime.test.ts"), "// different test candidate\n");
  assert.throws(() => checkPackageCoverage(f.repo, "core"), /stale test\/config inputs/);
  reports(f);
  const path = join(f.repo, "coverage/core/widget/source.json");
  const metadata = JSON.parse(readFileSync(path, "utf8"));
  delete metadata.inputs;
  writeFileSync(path, JSON.stringify(metadata));
  assert.throws(() => checkPackageCoverage(f.repo, "core"), /stale test\/config inputs/);
});

function workspaceFixture(dependencyKind = "devDependencies") {
  const f = fixture();
  const add = (name, dependencies = {}) => {
    const owner = join(f.repo, "packages", name);
    mkdirSync(join(owner, "js"), { recursive: true });
    const source = join(owner, "js/runtime.ts");
    writeFileSync(source, "export const value = () => 1;\n");
    writeFileSync(join(owner, "package.json"), JSON.stringify({ name: `@axiomasoft/chatom-${name}`, ...dependencies }));
    return { repo: f.repo, owner, source, name };
  };
  const poll = add("poll", { peerDependencies: { "@axiomasoft/chatom": "^1.0.0" } });
  const forum = add("forum", { [dependencyKind]: { "@axiomasoft/chatom-poll": "workspace:^" } });
  const unrelated = add("voice-message");
  return { core: f, poll, forum, unrelated };
}

test("coverage receipts follow transitive workspace dependencies including source, tests and config", () => {
  for (const kind of ["dependencies", "devDependencies", "peerDependencies", "optionalDependencies"]) {
    const { core, poll, forum, unrelated } = workspaceFixture(kind);
    reports(forum);
    assert.equal(checkPackageCoverage(forum.repo, "forum").files, 1);

    // An unrelated owner's changes must not turn this into a workspace-wide cache key.
    writeFileSync(unrelated.source, "export const unrelated = () => 2;\n");
    writeFileSync(join(unrelated.owner, "vitest.config.ts"), "export default {};\n");
    assert.equal(checkPackageCoverage(forum.repo, "forum").files, 1);

    for (const [path, value] of [
      [poll.source, "export const value = () => 2;\n"],
      [join(poll.owner, "js/runtime.test.ts"), "// changed peer tests\n"],
      [join(poll.owner, "vitest.config.ts"), "export default {};\n"],
      [join(poll.owner, "tsconfig.json"), '{"compilerOptions":{"strict":true}}\n'],
      [core.source, "export const value = () => 43;\n"],
      [join(core.owner, "js/runtime.test.ts"), "// changed transitive tests\n"],
      [join(core.owner, "vite.aliases.ts"), "export const aliases = [];\n"],
    ]) {
      writeFileSync(path, value);
      assert.throws(() => checkPackageCoverage(forum.repo, "forum"), /stale test\/config inputs/, `${kind}: ${path}`);
      reports(forum);
      assert.equal(checkPackageCoverage(forum.repo, "forum").files, 1);
    }

    writeFileSync(forum.source, "export const value = () => 3;\n");
    assert.throws(() => checkPackageCoverage(forum.repo, "forum"), /stale coverage/);
  }
});

test("coverage dependency resolution refuses missing workspace targets and owner manifests", () => {
  const { poll, forum } = workspaceFixture();
  reports(forum);
  const manifest = readFileSync(join(poll.owner, "package.json"));
  rmSync(join(poll.owner, "package.json"));
  assert.throws(() => checkPackageCoverage(forum.repo, "forum"), /Missing workspace dependency.*chatom-poll/);
  writeFileSync(join(poll.owner, "package.json"), manifest);

  rmSync(join(forum.owner, "package.json"));
  assert.throws(() => inputFingerprint(forum.owner, forum.repo), /Missing coverage owner manifest/);
});

test("coverage receipts traverse legal peer and development cycles without losing dependency inputs", () => {
  const { core, poll, forum, unrelated } = workspaceFixture();
  writeFileSync(join(core.owner, "package.json"), JSON.stringify({ name: "@axiomasoft/chatom", devDependencies: { "@axiomasoft/chatom-forum": "workspace:^" } }));
  reports(forum);
  assert.equal(checkPackageCoverage(forum.repo, "forum").files, 1);
  writeFileSync(unrelated.source, "export const unrelated = () => 2;\n");
  assert.equal(checkPackageCoverage(forum.repo, "forum").files, 1);
  writeFileSync(poll.source, "export const value = () => 2;\n");
  assert.throws(() => checkPackageCoverage(forum.repo, "forum"), /stale test\/config inputs/);
});

test("Vue and React observations deduplicate a shared source and preserve both branches", () => {
  const f = fixture();
  const map = mergeReports(f.owner, [fileReport(f.source, 1, [1, 0]), fileReport(f.source, 2, [0, 1])]);
  assert.deepEqual(map.files(), [f.source]);
  assert.equal(map.fileCoverageFor(f.source).data.s[0], 3);
  assert.equal(map.getCoverageSummary().branches.total, 2);
  assert.equal(map.getCoverageSummary().branches.covered, 2);
});

test("a report cannot substitute another owning package or conflicting file path", () => {
  const f = fixture();
  const other = fixture();
  assert.throws(() => mergeReports(f.owner, [fileReport(other.source)]), /outside owner/);
  const report = fileReport(f.source);
  report[f.source].path = other.source;
  assert.throws(() => mergeReports(f.owner, [report]), /path mismatch/);
});

test("exact core and companion floors reject each deficient metric without rounded passes", () => {
  for (const [name, spec] of Object.entries(packages)) {
    const summary = Object.fromEntries(Object.entries(spec.floors).map(([metric, floor]) => [metric, { total: 10000, covered: floor * 100, pct: floor }]));
    checkFloors(summary, spec.floors, name);
    for (const metric of Object.keys(spec.floors)) {
      const deficient = structuredClone(summary);
      deficient[metric].covered--;
      assert.throws(() => checkFloors(deficient, spec.floors, name), new RegExp(metric));
    }
  }
});

test("Knip retains external exports but detects a private orphan and unlisted dependency", () => {
  const repo = join(scratch, "knip");
  mkdirSync(repo);
  writeFileSync(join(repo, "package.json"), JSON.stringify({ name: "knip-control", type: "module", exports: { ".": "./index.ts" } }));
  writeFileSync(join(repo, "knip.json"), JSON.stringify({ entry: ["index.ts"], project: ["*.ts"], includeEntryExports: false }));
  writeFileSync(join(repo, "index.ts"), "export function externalOnly() { return 42; }\n");
  const run = () => spawnSync(process.execPath, [join(process.cwd(), "node_modules/knip/bin/knip.js"), "--directory", repo, "--config", "knip.json", "--no-progress"], { encoding: "utf8" });
  assert.equal(run().status, 0);
  writeFileSync(join(repo, "orphan.ts"), "export const orphan = 1;\n");
  assert.equal(run().status, 1);
  rmSync(join(repo, "orphan.ts"));
  // An installed dependency still needs an owning manifest declaration.
  mkdirSync(join(repo, "node_modules/unlisted"), { recursive: true });
  writeFileSync(join(repo, "node_modules/unlisted/package.json"), JSON.stringify({ name: "unlisted", main: "index.js" }));
  writeFileSync(join(repo, "node_modules/unlisted/index.js"), "module.exports = 42;\n");
  writeFileSync(join(repo, "index.ts"), "import value from 'unlisted'; export { value };\n");
  const result = run();
  assert.equal(result.status, 1);
  assert.match(result.stdout + result.stderr, /unlisted/i);
});

function builtGraph(files, companions = {}) {
  const repo = join(scratch, `graph-${serial++}`);
  for (const [path, source] of Object.entries(files)) {
    const file = join(repo, "packages/core/dist", path);
    mkdirSync(join(file, ".."), { recursive: true });
    writeFileSync(file, source);
  }
  for (const [owner, files] of Object.entries(companions)) {
    for (const [path, source] of Object.entries(files)) {
      const file = join(repo, "packages", owner, "dist", path);
      mkdirSync(join(file, ".."), { recursive: true });
      writeFileSync(file, source);
    }
  }
  return repo;
}

test("the bundle graph keeps headless entries free of frameworks and module UI free of siblings", () => {
  const clean = {
    "core/index.js": 'export const a = 1;\n',
    "vue/index.js": 'import { ref } from "vue";\nimport { b } from "@axiomasoft/chatom";\nexport { ref, b };\n',
    "react/index.js": 'import { jsx } from "react/jsx-runtime";\nexport { jsx };\n',
    "widget/chatom-widget.mjs": 'import "vue";\n',
  };
  assert.deepEqual(checkBundleGraph(builtGraph(clean)).entries, ["core", "react", "vue"]);
  const violating = {
    "core/index.js": { "import vue from \"vue\";": /core imports "vue"/, "import(\"laravel-echo\");": /laravel-echo/, "import \"@axiomasoft/chatom/poll/vue\";": /poll\/vue/ },
    "vue/index.js": { "import \"@axiomasoft/chatom/poll/vue\";": /vue imports "@axiomasoft\/chatom\/poll\/vue"/, "import \"react\";": /vue imports "react"/ },
  };
  for (const [path, cases] of Object.entries(violating)) {
    for (const [line, expected] of Object.entries(cases)) {
      assert.throws(() => checkBundleGraph(builtGraph({ ...clean, [path]: `${clean[path]}${line}\n` })), expected, `${path}: ${line}`);
    }
  }
  assert.throws(() => checkBundleGraph(builtGraph({ "widget/chatom-widget.mjs": "" })), /No built entries/);
  assert.throws(() => checkBundleGraph(builtGraph({ "core/index.js": "export {};", "forum/core/index.js": "export {};" })), /companion output remains in core/);
});

test("standalone companion bundles retain headless, framework and sibling boundaries", () => {
  const core = { "core/index.js": "export const value = 1;\n" };
  const companions = {
    attachments: {
      "headless/index.js": 'import { value } from "@axiomasoft/chatom"; export { value };\n',
      "vue/index.js": 'import "vue"; import "@axiomasoft/chatom/vue"; import "@axiomasoft/chatom-attachments";\n',
      "react/index.js": 'import "react/jsx-runtime"; import "@axiomasoft/chatom/react";\n',
    },
    forum: {
      "headless/index.js": 'import "@axiomasoft/chatom";\n',
      "vue/index.js": 'import "vue"; import "@axiomasoft/chatom/vue";\n',
    },
    poll: { "vue/index.js": 'import "vue"; import "@axiomasoft/chatom/vue";\n' },
    "voice-message": { "react/index.js": 'import "react/jsx-runtime";\n' },
  };
  assert.deepEqual(checkBundleGraph(builtGraph(core, companions)).entries,
    ["attachments/headless", "attachments/react", "attachments/vue", "core", "forum/headless", "forum/vue", "poll/vue", "voice-message/react"]);
  for (const specifier of ["@axiomasoft/chatom-poll/vue", "@axiomasoft/chatom-attachments", "@axiomasoft/chatom-forum", "@axiomasoft/chatom-forum/vue"]) {
    assert.throws(() => checkBundleGraph(builtGraph({ "core/index.js": `import "${specifier}";\n` }, companions)), /core imports/);
  }
  for (const [owner, entry, specifier] of [
    ["forum", "headless", "vue"],
    ["forum", "headless", "@axiomasoft/chatom/vue"],
    ["forum", "vue", "@axiomasoft/chatom-poll/vue"],
    ["forum", "vue", "@axiomasoft/chatom/forum"],
    ["forum", "vue", "../headless/index.js"],
    ["attachments", "headless", "vue"],
    ["attachments", "headless", "@axiomasoft/chatom/vue"],
    ["poll", "vue", "@axiomasoft/chatom-voice-message/vue"],
    ["poll", "vue", "@axiomasoft/chatom-attachments"],
    ["voice-message", "react", "@axiomasoft/chatom/vue"],
    ["attachments", "vue", "../react/index.js"],
  ]) {
    const invalid = structuredClone(companions);
    invalid[owner][`${entry}/index.js`] += `import "${specifier}";\n`;
    assert.throws(() => checkBundleGraph(builtGraph(core, invalid)), /imports/, `${owner}/${entry}: ${specifier}`);
  }
});

test("source ownership recognizes standalone npm names without allowing core or sibling imports", () => {
  const repo = join(scratch, `ownership-${serial++}`);
  for (const owner of ["core", "attachments", "poll", "voice-message", "forum"]) {
    const directory = join(repo, "packages", owner);
    mkdirSync(join(directory, "js"), { recursive: true });
    writeFileSync(join(directory, "composer.json"), JSON.stringify({ extra: { chatom: { owns: {
      paths: [`packages/${owner}/js`], "npm-exports": [owner === "core" ? "@axiomasoft/chatom" : `@axiomasoft/chatom-${owner}`],
    } } } }));
  }
  assert.deepEqual(checkSourceImports(repo, {
    "packages/attachments/js/vue/example.ts": 'import "@axiomasoft/chatom-attachments"; import "@axiomasoft/chatom/vue";',
    "packages/poll/js/vue/example.ts": 'import "@axiomasoft/chatom"; import "@axiomasoft/chatom/vue";',
    "packages/forum/js/headless/example.ts": 'import "@axiomasoft/chatom";',
    "packages/forum/js/vue/example.ts": 'import "@axiomasoft/chatom/vue";',
  }), []);
  for (const specifier of ["@axiomasoft/chatom-attachments", "@axiomasoft/chatom-poll/vue", "@axiomasoft/chatom-voice-message/react", "@axiomasoft/chatom-forum", "@axiomasoft/chatom-forum/vue"]) {
    assert.equal(checkSourceImports(repo, { "packages/core/js/core/example.ts": `import "${specifier}";` }).some((line) => line.includes("core imports module")), true);
  }
  assert.match(checkSourceImports(repo, {
    "packages/attachments/js/headless/example.ts": 'import "@axiomasoft/chatom-attachments/vue";',
    "packages/poll/js/vue/example.ts": 'import "@axiomasoft/chatom-voice-message/vue";',
    "packages/voice-message/js/vue/example.ts": 'import "../../../poll/js/vue/index.js";',
  }).join("\n"), /headless[\s\S]*imports module voice-message[\s\S]*relative import/);
});

test("each standalone owner's coverage inputs and output stay isolated", () => {
  const repo = join(scratch, `coverage-owners-${serial++}`);
  for (const owner of ["attachments", "poll", "voice-message", "forum"]) {
    const directory = join(repo, "packages", owner);
    mkdirSync(join(directory, "js"), { recursive: true });
    const source = join(directory, "js/runtime.ts");
    writeFileSync(source, "export const value = () => 1;\n");
    writeFileSync(join(directory, "package.json"), JSON.stringify({ name: `@axiomasoft/chatom-${owner}` }));
    writeFileSync(join(directory, "tsconfig.json"), "{}\n");
    for (const context of packages[owner].contexts) {
      const destination = join(repo, "coverage", owner, context);
      mkdirSync(destination, { recursive: true });
      const report = JSON.stringify(fileReport(source));
      writeFileSync(join(destination, "coverage-final.json"), report);
      writeFileSync(join(destination, "source.json"), JSON.stringify({ package: owner, context, run: "companion-run",
        sources: sourceFingerprint(directory), inputs: inputFingerprint(directory, repo), report: createHash("sha256").update(report).digest("hex") }));
    }
    assert.equal(checkPackageCoverage(repo, owner).files, 1);
    writeFileSync(join(directory, "tsconfig.json"), '{"compilerOptions":{"strict":true}}\n');
    assert.throws(() => checkPackageCoverage(repo, owner), /stale test\/config inputs/);
  }
});
