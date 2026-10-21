/**
 * Build, declaration, typecheck and test steps of feature JS without its own npm workspace,
 * run from packages/core. Each module keeps one vite/vitest config per entry (`core`/`headless`, `vue`, `react`),
 * all emitting into packages/core/dist/<m>/<entry>. Usage: build-module-js.mjs [build|types|typecheck|test]
 */
import { existsSync, mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from "node:fs";
import { dirname, join, relative, resolve, sep } from "node:path";
import { spawnSync } from "node:child_process";
import { createRequire } from "node:module";
import { fileURLToPath, pathToFileURL } from "node:url";

const core = resolve(dirname(fileURLToPath(import.meta.url)), "../packages/core");
const requireFromCore = createRequire(join(core, "package.json"));
const owner = JSON.parse(readFileSync(join(core, "package.json"), "utf8"));
const packagesDir = dirname(core);
const entries = ["core", "headless", "vue", "react"];

const moduleRoots = new Map(
  readdirSync(packagesDir, { withFileTypes: true }).filter((entry) => entry.isDirectory() && !["core", "testkit"].includes(entry.name))
    .map((entry) => [entry.name, join(packagesDir, entry.name)])
    .filter(([, path]) => existsSync(join(path, "js")) && !existsSync(join(path, "package.json"))),
);
const modules = [...moduleRoots.keys()].sort();

function run(command, args, cwd = core) {
  const result = spawnSync(command, args, { cwd, stdio: "inherit" });
  if (result.error || result.status !== 0) throw new Error(`${command} ${args.join(" ")} (${relative(core, cwd) || "."}) failed: ${result.error?.message ?? `exit ${result.status}`}`);
}

function withOwnerConfig(action) {
  const temporaryDir = mkdtempSync(join(core, ".legacy-js-"));
  try {
    action(temporaryDir);
  } finally {
    rmSync(temporaryDir, { recursive: true, force: true });
  }
}

function stageConfig(config, destination) {
  const ts = requireFromCore("typescript");
  let source = readFileSync(config, "utf8");
  // Rebase relative config imports as well as URLs; source files themselves never move.
  for (const imported of ts.preProcessFile(source).importedFiles.toReversed()) {
    if (!imported.fileName.startsWith(".")) continue;
    const start = source.indexOf(imported.fileName, imported.pos);
    source = source.slice(0, start) + resolve(dirname(config), imported.fileName) + source.slice(start + imported.fileName.length);
  }
  writeFileSync(destination, source.replaceAll("import.meta.url", JSON.stringify(pathToFileURL(config).href)));
}

function buildModule(config, outDir) {
  withOwnerConfig((temporaryDir) => {
    const ownerConfig = join(temporaryDir, "config.mts");
    // Vite resolves tooling from the config location rather than the command cwd.
    stageConfig(config, ownerConfig);
    run("vite", ["build", "-c", ownerConfig, "--outDir", outDir]);
  });
}

function checkModule(project, args) {
  withOwnerConfig((temporaryDir) => {
    const ts = requireFromCore("typescript");
    const parsed = ts.getParsedCommandLineOfConfigFile(project, {}, {
      ...ts.sys,
      onUnRecoverableConfigFileDiagnostic(error) { throw new Error(ts.flattenDiagnosticMessageText(error.messageText, "\n")); },
    });
    if (parsed.errors.length) throw new Error(ts.formatDiagnostics(parsed.errors, {
      getCanonicalFileName: (file) => file, getCurrentDirectory: () => core, getNewLine: () => "\n",
    }));
    // Declaration emit needs native package ancestry to preserve public Vue import names.
    const paths = args.includes("--noEmit") ? { "*": [join(core, "node_modules", "*")] } : {};
    for (const [subpath, exported] of Object.entries(owner.exports)) {
      if (exported.types) paths[owner.name + (subpath === "." ? "" : subpath.slice(1))] = [join(core, exported.types)];
    }
    // Legacy forum tests retain this transitional poll specifier.
    if (args.includes("--noEmit")) paths[`${owner.name}/poll/vue`] = [join(packagesDir, "poll/js/vue/index.ts")];
    for (const [name, targets] of Object.entries(parsed.options.paths ?? {})) {
      paths[name] = targets.map((target) => resolve(parsed.options.baseUrl ?? parsed.options.pathsBasePath ?? dirname(project), target));
    }
    const ownerConfig = join(temporaryDir, "tsconfig.json");
    // Extending the original retains its include/exclude, rootDir and strict compiler options.
    writeFileSync(ownerConfig, JSON.stringify({ extends: project, compilerOptions: { paths } }));
    run(compiler(project), ["-p", ownerConfig, ...args]);
  });
}

function testModule(config, moduleRoot) {
  withOwnerConfig((temporaryDir) => {
    stageConfig(config, join(temporaryDir, "source.mts"));
    const aliases = Object.keys({ ...owner.peerDependencies, ...owner.devDependencies })
      .map((name) => ({ find: name, replacement: join(core, "node_modules", name) }));
    const ownerConfig = join(temporaryDir, "config.mts");
    writeFileSync(ownerConfig, `import original from "./source.mts";
import { mergeConfig } from "vitest/config";
export default mergeConfig(original, { resolve: { alias: ${JSON.stringify(aliases)} } });\n`);
    // Keep test discovery, relative setup files and coverage rooted in the original module.
    run("vitest", ["run", "-c", ownerConfig], moduleRoot);
  });
}

const js = (module) => join(moduleRoots.get(module), "js");
const found = (path) => existsSync(path);
const tsconfig = (module, entry, name) => (entry ? join(js(module), entry, name) : join(js(module), name));
const projects = (module, name) => [tsconfig(module, "", name), tsconfig(module, "react", name)].filter(found);
const compiler = (project) => (project.split(sep).includes("react") ? "tsc" : "vue-tsc");

const steps = {
  build() {
    for (const module of modules) {
      for (const entry of entries) {
        const config = join(js(module), entry, "vite.config.ts");
        if (found(config)) buildModule(config, join(core, "dist", module, entry));
      }
    }
  },
  types() {
    for (const module of modules) for (const project of projects(module, "tsconfig.build.json")) checkModule(project, ["--outDir", join(core, "dist", module)]);
  },
  typecheck() {
    for (const module of modules) for (const project of projects(module, "tsconfig.json")) checkModule(project, ["--noEmit"]);
  },
  test() {
    for (const module of modules) {
      const configs = [join(js(module), "vitest.config.ts"), ...entries.map((entry) => join(js(module), entry, "vitest.config.ts"))].filter(found);
      for (const config of configs) testModule(config, moduleRoots.get(module));
    }
  },
};

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const step = process.argv[2] ?? "build";
  if (!(step in steps)) throw new Error(`Usage: build-module-js.mjs ${Object.keys(steps).join("|")}`);
  steps[step]();
}
