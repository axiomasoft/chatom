import { readdirSync, readFileSync, writeFileSync } from "node:fs";
import { join } from "node:path";

// vue-tsc emits .vue.d.ts files. Explicit .vue.js specifiers resolve those
// declarations in both Node16 ESM and bundler mode without ambient shims.
function finalize(directory) {
  for (const entry of readdirSync(directory, { withFileTypes: true })) {
    const path = join(directory, entry.name);
    if (entry.isDirectory()) {
      finalize(path);
    } else if (entry.name.endsWith(".d.ts")) {
      const source = readFileSync(path, "utf8");
      writeFileSync(path, source.replace(/(["'])([^"']+\.vue)\1/g, "$1$2.js$1"));
    } else if (entry.name.endsWith(".css")) {
      writeFileSync(`${path}.d.ts`, "export {};\n");
      // Relative CSS imports in React declarations use TypeScript's arbitrary
      // extension lookup; package export conditions still point at .css.d.ts.
      writeFileSync(path.replace(/\.css$/, ".d.css.ts"), "export {};\n");
    } else if (entry.name === "chatom-widget.js") {
      // The script asset registers the element; it has no ESM exports.
      writeFileSync(join(directory, "chatom-widget.d.ts"), "export {};\n");
    }
  }
}

finalize("dist");
