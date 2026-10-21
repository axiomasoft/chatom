/**
 * Bundle graph of each packed subpath consumer (O3.5, source-review D3): every src/<consumer>.ts is bundled with
 * esbuild against the installed core and companion tarballs and the metafile inputs are matched against what the
 * consumer may reach. A headless entry reaches no Vue, React, laravel-echo or third-party code; a module entry
 * reaches core, its own framework and its own module dist, never another module. Prints a JSON report; exit 1 on any
 * violation. Sizes are reported, not asserted: tree shaking is not a promise of zero size.
 */
import { build } from "esbuild";
import { readdirSync } from "node:fs";

const framework = { vue: ["vue"], react: ["react"] };
const rules = {
  headless: { areas: ["core"], libs: [] },
  vue: { areas: ["core", "vue"], libs: framework.vue },
  react: { areas: ["core", "react"], libs: framework.react },
  widget: { areas: ["core", "vue", "widget"], libs: framework.vue },
  forum: { areas: ["core", "forum/headless"], libs: [] },
  "forum-vue": { areas: ["core", "vue", "forum/headless", "forum/vue"], libs: framework.vue },
  attachments: { areas: ["core", "attachments/headless"], libs: [] },
  "attachments-vue": { areas: ["core", "vue", "attachments/headless", "attachments/vue"], libs: framework.vue },
  "attachments-react": { areas: ["core", "react", "attachments/headless", "attachments/react"], libs: framework.react },
  "poll-vue": { areas: ["core", "vue", "poll/vue"], libs: framework.vue },
  "poll-react": { areas: ["core", "react", "poll/react"], libs: framework.react },
  "voice-message-vue": { areas: ["core", "vue", "voice-message/vue"], libs: framework.vue },
  "voice-message-react": { areas: ["core", "react", "voice-message/react"], libs: framework.react },
};
const modules = new Set(["attachments", "forum", "poll", "voice-message"]);

/** The chatom dist area (`core`, `vue`, `poll/vue`, …) or third-party library of one bundled input; null for own source. */
const classify = (input) => {
  const path = input.replaceAll("\\", "/");
  const companion = path.match(/node_modules\/@axiomasoft\/chatom-([^/]+)\/dist\/([^/]+)\//);
  if (companion && modules.has(companion[1])) return { area: `${companion[1]}/${companion[2]}` };
  const core = path.match(/node_modules\/@axiomasoft\/chatom\/dist\/([^/]+)\//);
  if (core) return { area: core[1] };
  // The last node_modules segment names the package (a pnpm store path nests several).
  const pkg = path.match(/.*node_modules\/((?:@[^/]+\/)?[^/]+)\//);
  if (!pkg) return null;
  const name = pkg[1];
  if (name === "vue" || name.startsWith("@vue/")) return { lib: "vue" };
  if (["react", "react-dom", "scheduler"].includes(name)) return { lib: "react" };
  if (["laravel-echo", "pusher-js"].includes(name)) return { lib: "echo" };
  return { lib: name };
};

const report = {};
let failed = false;
const consumers = readdirSync("src").filter((file) => file.endsWith(".ts")).map((file) => file.slice(0, -3)).sort();

for (const consumer of consumers) {
  const rule = rules[consumer];
  if (!rule) {
    report[consumer] = { ok: false, violations: ["no graph rule for this consumer"] };
    failed = true;
    continue;
  }
  const result = await build({
    entryPoints: [`src/${consumer}.ts`],
    bundle: true,
    format: "esm",
    platform: "browser",
    outdir: `out/${consumer}`,
    metafile: true,
    logLevel: "silent",
    loader: { ".css": "css" },
    // Only for a dry run against a linked workspace package; an npm install has no links to keep.
    preserveSymlinks: process.env.CHECK_GRAPH_PRESERVE_SYMLINKS === "1",
  });
  const areas = new Set();
  const libs = new Set();
  for (const input of Object.keys(result.metafile.inputs)) {
    const kind = classify(input);
    if (kind?.area) areas.add(kind.area);
    if (kind?.lib) libs.add(kind.lib);
  }
  const violations = [
    ...[...areas].filter((area) => !rule.areas.includes(area)).map((area) => `reaches dist/${area}`),
    ...[...libs].filter((lib) => !rule.libs.includes(lib)).map((lib) => `reaches ${lib}`),
  ];
  const bytes = Object.values(result.metafile.outputs).reduce((sum, output) => sum + output.bytes, 0);
  report[consumer] = { ok: violations.length === 0, areas: [...areas].sort(), libs: [...libs].sort(), bytes, violations };
  failed ||= violations.length > 0;
}

console.log(JSON.stringify(report, null, 2));
process.exit(failed ? 1 : 0);
