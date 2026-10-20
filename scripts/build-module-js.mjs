/**
 * Build, declaration, typecheck and test steps of the feature JS under packages/<m>/js or core modules,
 * run from packages/core. Each module keeps one vite/vitest config per entry (`core`/`headless`, `vue`, `react`),
 * all emitting into packages/core/dist/<m>/<entry>. Usage: build-module-js.mjs [build|types|typecheck|test]
 */
import { existsSync, readdirSync } from "node:fs";
import { dirname, join, relative, resolve, sep } from "node:path";
import { spawnSync } from "node:child_process";
import { fileURLToPath } from "node:url";

const core = resolve(dirname(fileURLToPath(import.meta.url)), "../packages/core");
const modulesDir = join(core, "modules");
const packagesDir = dirname(core);
const entries = ["core", "headless", "vue", "react"];

const moduleRoots = new Map([
  ...readdirSync(modulesDir, { withFileTypes: true }).filter((entry) => entry.isDirectory())
    .map((entry) => [entry.name, join(modulesDir, entry.name)]),
  ...readdirSync(packagesDir, { withFileTypes: true }).filter((entry) => entry.isDirectory() && !["core", "testkit"].includes(entry.name))
    .map((entry) => [entry.name, join(packagesDir, entry.name)]),
].filter(([, path]) => existsSync(join(path, "js"))));
const modules = [...moduleRoots.keys()].sort();

function run(command, args, cwd = core) {
  const result = spawnSync(command, args, { cwd, stdio: "inherit" });
  if (result.error || result.status !== 0) throw new Error(`${command} ${args.join(" ")} (${relative(core, cwd) || "."}) failed: ${result.error?.message ?? `exit ${result.status}`}`);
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
        if (found(config)) run("vite", ["build", "-c", config, "--outDir", join(core, "dist", module, entry)]);
      }
    }
  },
  types() {
    for (const module of modules) for (const project of projects(module, "tsconfig.build.json")) run(compiler(project), ["-p", project, "--outDir", join(core, "dist", module)]);
  },
  typecheck() {
    for (const module of modules) for (const project of projects(module, "tsconfig.json")) run(compiler(project), ["-p", project, "--noEmit"]);
  },
  test() {
    for (const module of modules) {
      const configs = [join(js(module), "vitest.config.ts"), ...entries.map((entry) => join(js(module), entry, "vitest.config.ts"))].filter(found);
      for (const config of configs) run("vitest", ["run", "-c", config], moduleRoots.get(module));
    }
  },
};

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const step = process.argv[2] ?? "build";
  if (!(step in steps)) throw new Error(`Usage: build-module-js.mjs ${Object.keys(steps).join("|")}`);
  steps[step]();
}
